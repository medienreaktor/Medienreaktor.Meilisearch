<?php

declare(strict_types=1);

namespace Medienreaktor\Meilisearch\Domain\Service;

use Meilisearch\Search\SearchResult;

/**
 * Interface IndexInterface
 */
interface IndexInterface
{
    /**
     * Create the index and update settings.
     */
    public function createIndex(): void;

    /**
     * Create a fresh, fully-configured build index for a zero-downtime rebuild
     * and return its name. Index into it via addDocuments($docs, $name), then
     * hand the name to swapBuildIndex().
     */
    public function createBuildIndex(): string;

    /**
     * Copy documents this rebuild does not produce itself (e.g. the asset
     * indexer's) from the live index into the build index, so the swap does not
     * drop them. Driven by the "indexing.preserveOnRebuild" setting.
     *
     * @return array<string,int> Number of copied documents per configured label
     */
    public function preserveDocuments(string $buildIndexName): array;

    /**
     * Atomically swap a freshly-built index into the live index, then drop the
     * old data. Aborts (leaving live untouched) if the build index is empty.
     */
    public function swapBuildIndex(string $buildIndexName): void;

    /**
     * Discard a build index (error cleanup); live is left untouched.
     */
    public function deleteBuildIndex(string $buildIndexName): void;

    /**
     * @param array<array<string, mixed>> $documents Documents to add to the index
     * @param string|null $targetIndexName Write to this index instead of the live one
     * @return void
     */
    public function addDocuments(array $documents, ?string $targetIndexName = null): void;

    /**
     * @param array<int|string> $documents Ids of the documents to delete from the index
     * @param string|null $targetIndexName Delete from this index instead of the live one
     * @return void
     */
    public function deleteDocuments(array $documents, ?string $targetIndexName = null): void;

    /**
     * Delete every indexed variant of the given node aggregates.
     *
     * @param array<int,string> $nodeIdentifiers Node aggregate identifiers
     * @param string|null $targetIndexName Delete from this index instead of the live one
     * @return void
     */
    public function deleteByIdentifiers(array $nodeIdentifiers, ?string $targetIndexName = null): void;

    /**
     * Block until the index has no unfinished task left, failing if any task this
     * instance enqueued did not succeed.
     *
     * @param int $timeoutInSeconds
     * @return void
     */
    public function waitForPendingTasks(int $timeoutInSeconds): void;

    /**
     * Delete all documents from the index.
     *
     * @return void
     */
    public function deleteAllDocuments(): void;

    /**
     * Delete documents matching the given Meilisearch filter expression(s).
     *
     * @param array<int,string>|string $filter Filter clauses (joined with AND) or raw filter string
     * @param string|null $targetIndexName Delete from this index instead of the live one
     * @return void
     */
    public function deleteByFilter(array|string $filter, ?string $targetIndexName = null): void;

    /**
     * Look up all document ids that share the same logical __identifier.
     * Used to find all dimension variants of a node or asset.
     *
     * @param string $identifier
     * @return array<int,string>
     */
    public function findAllIdentifiersByIdentifier(string $identifier);

    /**
     * Delete the index itself, documents and settings alike.
     *
     * @return void
     */
    public function deleteIndex(): void;

    /**
     * @return string
     */
    public function getIndexName(): string;

    /**
     * Perform a search.
     *
     * @param string $query
     * @param array<string, mixed> $parameters Meilisearch search parameters; a list of filter clauses is joined with AND
     * @return SearchResult
     */
    public function search(string $query, array $parameters): SearchResult;
}
