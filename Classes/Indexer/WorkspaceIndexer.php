<?php

declare(strict_types=1);

namespace Medienreaktor\Meilisearch\Indexer;

/*
 * This file is part of the Flowpack.ElasticSearch.ContentRepositoryAdaptor package.
 *
 * (c) Contributors of the Neos Project - www.neos.io
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Medienreaktor\Meilisearch\Exception;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeNames;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\CountDescendantNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\NodeType\NodeTypeCriteria;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Search\Indexer\NodeIndexingManager;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;

/**
 * Workspace Indexer for Content Repository Nodes.
 *
 * @Flow\Scope("singleton")
 */
final class WorkspaceIndexer
{
    /**
     * @var NodeIndexingManager
     * @Flow\Inject
     */
    protected $nodeIndexingManager;

    /**
     * @Flow\Inject
     * @var NodeIndexer
     */
    protected $nodeIndexer;


    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    /**
     * Lazily computed once per run (singleton) and per content repository: the
     * node type criteria matching all fulltext roots. Iterating the node types
     * on every dimension would be wasteful.
     *
     * @var array<string,NodeTypeCriteria>
     */
    private array $fulltextRootCriteria = [];

    /**
     * @param ContentRepositoryId $contentRepositoryId
     * @param WorkspaceName $workspaceName
     * @param int|null $limit
     * @param callable|null $callback Called after each dimension space point
     * @param callable|null $singleCallback Called after each visited node
     * @param bool $skipRemoval
     * @param string|null $targetIndexName
     * @return int
     */
    public function index(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, $limit = null, ?callable $callback = null, ?callable $singleCallback = null, bool $skipRemoval = false, ?string $targetIndexName = null): int
    {
        $count = 0;
        $contentRepository = $this->contentRepositoryRegistry->get($contentRepositoryId);
        $dimensionSpacePoints = $contentRepository->getVariationGraph()->getDimensionSpacePoints();

        if ($dimensionSpacePoints->isEmpty()) {
            $count += $this->indexWithDimensions($contentRepositoryId, $workspaceName, DimensionSpacePoint::createWithoutDimensions(), $limit, $callback, $singleCallback, $skipRemoval, $targetIndexName);
        } else {
            foreach ($dimensionSpacePoints as $dimensionSpacePoint) {
                $count += $this->indexWithDimensions($contentRepositoryId, $workspaceName, $dimensionSpacePoint, $limit, $callback, $singleCallback, $skipRemoval, $targetIndexName);
            }
        }

        return $count;
    }

    /**
     * Counts how many nodes index() would visit: the fulltext roots below the
     * sites root plus the sites root itself, per dimension. Cheap SQL COUNT, no
     * nodes are materialised — used to give the build a determinate progress bar.
     */
    public function count(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): int
    {
        $contentRepository = $this->contentRepositoryRegistry->get($contentRepositoryId);
        $dimensionSpacePoints = $contentRepository->getVariationGraph()->getDimensionSpacePoints();
        $dimensionSpacePoints = $dimensionSpacePoints->isEmpty()
            ? [DimensionSpacePoint::createWithoutDimensions()]
            : $dimensionSpacePoints;

        $contentGraph = $contentRepository->getContentGraph($workspaceName);
        $rootNodeAggregateId = $this->sitesRootNodeAggregateId($contentGraph, $contentRepositoryId, $workspaceName);

        $rootNodeTypeCriteria = $this->fulltextRootNodeTypeCriteria($contentRepository);
        $total = 0;
        foreach ($dimensionSpacePoints as $dimensionSpacePoint) {
            $subgraph = $contentGraph->getSubgraph($dimensionSpacePoint, NodeIndexer::visibilityConstraints());
            $total += $subgraph->countDescendantNodes($rootNodeAggregateId, CountDescendantNodesFilter::create(nodeTypes: $rootNodeTypeCriteria));
            // The sites root itself is visited before the descendants.
            $total++;
        }
        return $total;
    }

    /**
     * The sites root, the node every walk starts from. Without one there is no site
     * to index, and a rebuild must not go on to swap an empty index live.
     *
     * @throws Exception
     */
    private function sitesRootNodeAggregateId(ContentGraphInterface $contentGraph, ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): NodeAggregateId
    {
        $rootNodeAggregate = $contentGraph->findRootNodeAggregateByType(NodeTypeNameFactory::forSites());
        if ($rootNodeAggregate === null) {
            throw new Exception(sprintf(
                'Workspace "%s" in content repository "%s" has no sites root node. Run ./flow cr:setup and import or create a site first.',
                $workspaceName->value,
                $contentRepositoryId->value
            ), 1764697202);
        }
        return $rootNodeAggregate->nodeAggregateId;
    }

    /**
     * Node type criteria matching every fulltext root (search.fulltext.isRoot).
     * We only iterate those: each becomes one search document, and their content
     * descendants' fulltext is collected during extraction — so visiting the
     * content nodes themselves would just re-extract the same document.
     *
     * Only the types that declare isRoot themselves are named: NodeTypeCriteria
     * expands every entry to its subtypes, so naming the inheriting types as
     * well would only bloat the generated IN (...) — normally this comes down to
     * the single abstract Neos.Neos:Document.
     */
    /**
     * Whether a node type is a fulltext root, by its configuration and with the
     * answer kept per type: the walk asks for every node of the site.
     *
     * @return \Closure(string): bool
     */
    private function fulltextRootMatcher(ContentRepository $contentRepository): \Closure
    {
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        $answers = [];

        return static function (string $nodeTypeName) use ($nodeTypeManager, &$answers): bool {
            if (!isset($answers[$nodeTypeName])) {
                $search = $nodeTypeManager->getNodeType($nodeTypeName)?->getConfiguration('search');
                $answers[$nodeTypeName] = is_array($search) && ($search['fulltext']['isRoot'] ?? false) === true;
            }

            return $answers[$nodeTypeName];
        };
    }

    public function fulltextRootNodeTypeCriteria(ContentRepository $contentRepository): NodeTypeCriteria
    {
        $cacheKey = $contentRepository->id->value;
        if (isset($this->fulltextRootCriteria[$cacheKey])) {
            return $this->fulltextRootCriteria[$cacheKey];
        }

        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        $isFulltextRoot = static function (NodeType $nodeType): bool {
            $search = $nodeType->getConfiguration('search');
            return is_array($search) && ($search['fulltext']['isRoot'] ?? false) === true;
        };

        $rootNodeTypes = [];
        foreach ($nodeTypeManager->getNodeTypes(true) as $nodeType) {
            if ($isFulltextRoot($nodeType)) {
                $rootNodeTypes[$nodeType->name->value] = $nodeType;
            }
        }
        if ($rootNodeTypes === []) {
            // An empty allow-list means "everything" to NodeTypeCriteria, which would
            // silently turn the fulltext-root filter into a full graph walk.
            throw new Exception(sprintf(
                'No node type in content repository "%s" is configured as a fulltext root (search.fulltext.isRoot). Refusing to index, because an empty criteria would match every node instead.',
                $cacheKey
            ), 1756100000);
        }

        $inheritsIsRoot = [];
        $optedOut = [];
        foreach ($rootNodeTypes as $rootNodeType) {
            foreach ($nodeTypeManager->getSubNodeTypes($rootNodeType->name, true) as $subNodeType) {
                if ($isFulltextRoot($subNodeType)) {
                    $inheritsIsRoot[$subNodeType->name->value] = true;
                } else {
                    // Switched isRoot off again — it has to be excluded explicitly,
                    // or the supertype's expansion would pull it back in.
                    $optedOut[$subNodeType->name->value] = true;
                }
            }
        }

        // An exclusion is expanded to its subtypes too and wins over an inclusion,
        // so a type that opts out while one of its own subtypes re-enables isRoot
        // cannot be expressed. Keep such a type in: visiting a few extra nodes only
        // costs time (they resolve to their nearest fulltext root), whereas
        // excluding them would drop documents from the index.
        foreach (array_keys($optedOut) as $optedOutNodeTypeName) {
            foreach ($nodeTypeManager->getSubNodeTypes($optedOutNodeTypeName, true) as $subNodeType) {
                if ($isFulltextRoot($subNodeType)) {
                    unset($optedOut[$optedOutNodeTypeName]);
                    break;
                }
            }
        }

        $declaringNodeTypeNames = array_values(array_diff(array_keys($rootNodeTypes), array_keys($inheritsIsRoot)));

        return $this->fulltextRootCriteria[$cacheKey] = NodeTypeCriteria::create(
            NodeTypeNames::fromStringArray($declaringNodeTypeNames),
            NodeTypeNames::fromStringArray(array_keys($optedOut))
        );
    }

    /**
     * @param ContentRepositoryId $contentRepositoryId
     * @param WorkspaceName $workspaceName
     * @param DimensionSpacePoint $dimensionSpacePoint
     * @param int|null $limit
     * @param callable|null $callback
     * @param callable|null $singleCallback
     * @param bool $skipRemoval
     * @param string|null $targetIndexName
     * @return int
     */
    public function indexWithDimensions(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, DimensionSpacePoint $dimensionSpacePoint, ?int $limit = null, ?callable $callback = null, ?callable $singleCallback = null, bool $skipRemoval = false, ?string $targetIndexName = null): int
    {
        $contentRepository = $this->contentRepositoryRegistry->get($contentRepositoryId);
        $contentGraph = $contentRepository->getContentGraph($workspaceName);

        $rootNodeAggregateId = $this->sitesRootNodeAggregateId($contentGraph, $contentRepositoryId, $workspaceName);
        $subgraph = $contentGraph->getSubgraph($dimensionSpacePoint, NodeIndexer::visibilityConstraints());

        $rootNode = $subgraph->findNodeById($rootNodeAggregateId);
        if ($rootNode === null) {
            // A root node covers every dimension space point, so this means a broken
            // projection. Failing keeps a rebuild from swapping an incomplete index live.
            throw new Exception(sprintf(
                'The sites root node is not visible in dimension %s of workspace "%s" in content repository "%s".',
                $dimensionSpacePoint->toJson(),
                $workspaceName->value,
                $contentRepositoryId->value
            ), 1764697201);
        }
        $indexedNodes = 0;

        $this->nodeIndexer->indexSingleNode($rootNode, $skipRemoval, $targetIndexName);
        $indexedNodes++;
        if ($singleCallback !== null) {
            $singleCallback($workspaceName, $indexedNodes, $dimensionSpacePoint);
        }

        // The tree is walked one parent's children at a time, and each fulltext root is
        // indexed as it is found. Asking for all descendants at once loaded every
        // document of the site with all its properties before indexing the first, which
        // for a catalogue of 10,000 products outgrew 8G. Depth first, so that the
        // pending parents stay few.
        $isFulltextRoot = $this->fulltextRootMatcher($contentRepository);
        $pending = [$rootNode->aggregateId];
        while ($pending !== []) {
            $parentId = array_pop($pending);
            $childIds = [];
            foreach ($subgraph->findChildNodes($parentId, FindChildNodesFilter::create()) as $childNode) {
                $childIds[] = $childNode->aggregateId;
                if (!$isFulltextRoot($childNode->nodeTypeName->value)) {
                    continue;
                }
                // $indexedNodes already counts the sites root, so this caps the visited
                // nodes at exactly $limit per dimension — which is what the progress
                // bar's maximum is calculated from.
                if ($limit !== null && $indexedNodes >= $limit) {
                    break 2;
                }

                $this->nodeIndexer->indexSingleNode($childNode, $skipRemoval, $targetIndexName);
                $indexedNodes++;
                if ($singleCallback !== null) {
                    $singleCallback($workspaceName, $indexedNodes, $dimensionSpacePoint);
                }
            }
            // Reversed, so that the first child is the next to be walked.
            foreach (array_reverse($childIds) as $childId) {
                $pending[] = $childId;
            }
        }

        $this->nodeIndexer->flush($targetIndexName);

        if ($callback !== null) {
            $callback($workspaceName, $indexedNodes, $dimensionSpacePoint);
        }

        return $indexedNodes;
    }
}
