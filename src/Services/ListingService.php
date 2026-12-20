<?php

declare(strict_types=1);

namespace Brackets\AdminListing\Services;

use Brackets\AdminListing\Contracts\Listing;
use Brackets\AdminListing\Dtos\ListingQuery;
use Brackets\AdminListing\Exceptions\ModelNotTranslatableException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ListingService implements Listing
{
    private const string TRIMMED_CHARACTERS = " \n\r\t\v\0";

    private Builder $query;

    private int $currentPage;

    private int $perPage;

    private string $pageColumnName = 'page';

    private bool $hasPagination = false;

    private string $locale;

    private string $orderBy;

    private string $orderDirection = 'asc';

    private ?string $search;

    /** @var array<string> */
    private array $searchIn = [];

    private ?bool $unaccentAvailable = null;

    public function __construct(
        private readonly DatabaseManager $databaseManager,
        private readonly Model $model,
        private readonly bool $modelHasTranslations = false,
        string $defaultLocale = 'en',
    ) {
        if ($this->modelHasTranslations) {
            $this->locale = $this->model->locale ?: $defaultLocale;
        }

        $this->query = $this->model->newQuery();
        $this->orderBy = $this->model->getKeyName();
    }

    /**
     * @return LengthAwarePaginator|Collection LengthAwarePaginator when pagination was attached, Collection otherwise
     */
    public function processRequestAndGet(
        ListingQuery $listingQuery,
        ?callable $modifyQuery = null,
        ?string $locale = null,
    ): LengthAwarePaginator|Collection {
        $this->attachOrdering($listingQuery->orderBy, $listingQuery->orderDirection)->attachSearch(
            $listingQuery->search,
            $listingQuery->searchIn ?? [],
        );

        // attach pagination only when bulk filter is disabled
        if (!$listingQuery->bulk) {
            $this->attachPagination($listingQuery->page, $listingQuery->perPage);
        }

        if ($modifyQuery !== null) {
            $this->modifyQuery($modifyQuery);
        }

        if ($locale !== null) {
            $this->setLocale($locale);
        }

        // bulk filter enabled — return only primary keys
        if ($listingQuery->bulk) {
            return $this->get(['id']);
        }

        return $this->get($listingQuery->columns);
    }

    /**
     * This method is only valid for Translatable models
     *
     * @throws ModelNotTranslatableException
     */
    public function setLocale(string $locale): self
    {
        if (!$this->modelHasTranslations) {
            throw new ModelNotTranslatableException('Model is not translatable, so you cannot set locale');
        }
        $this->locale = $locale;

        return $this;
    }

    /**
     * Any repeated call to this method is going to have no effect and original ordering is going to be used.
     * This is due to the limitation of the Illuminate\Database\Eloquent\Builder.
     */
    public function attachOrdering(string $orderBy, string $orderDirection = 'asc'): self
    {
        $this->orderBy = $orderBy;
        $this->orderDirection = $orderDirection;

        return $this;
    }

    public function attachSearch(?string $search, array $searchIn): self
    {
        $this->search = $search;
        $this->searchIn = $searchIn;

        return $this;
    }

    public function attachPagination(int $currentPage, int $perPage = 10, string $pageColumnName = 'page'): self
    {
        $this->hasPagination = true;
        $this->currentPage = $currentPage;
        $this->perPage = $perPage;
        $this->pageColumnName = $pageColumnName;

        return $this;
    }

    public function modifyQuery(callable $modifyQuery): self
    {
        $modifyQuery($this->query);

        return $this;
    }

    /**
     * @return LengthAwarePaginator|Collection LengthAwarePaginator when pagination was attached, Collection otherwise
     */
    public function get(array $columns = ['*']): LengthAwarePaginator|Collection
    {
        $columns = (new Collection($columns))->map(fn ($column) => $this->parseFullColumnName($column));

        $this->buildOrdering();
        $this->buildSearch();

        return $this->buildPaginationAndGetResult($columns);
    }

    /**
     * Set the default locale on each model in the result collection for translatable models.
     */
    private function processResultCollection(Collection $collection): void
    {
        if ($this->modelHasTranslations) {
            $collection->each(function (Model $model): void {
                if (method_exists($model, 'setLocale')) {
                    $model->setLocale($this->locale);
                }
            });
        }
    }

    /**
     * @return array<string, string|bool>
     */
    private function parseFullColumnName(string $column): array
    {
        if (Str::contains($column, '.')) {
            [$table, $column] = explode('.', $column, 2);
        } else {
            $table = $this->model->getTable();
        }

        $translatable = false;
        if (
            property_exists($this->model, 'translatable')
            && is_array($this->model->translatable)
            && in_array($column, $this->model->translatable, true)
        ) {
            $translatable = true;
        }

        return compact('table', 'column', 'translatable');
    }

    /**
     * @param array<string, string|bool> $column
     */
    private function materializeColumnName(array $column, bool $translated = false): string
    {
        $name = sprintf('%s.%s', $column['table'], $column['column']);
        if ($translated && $column['translatable']) {
            $name = sprintf('%s->%s', $name, $this->locale);
        }

        return $name;
    }

    /**
     * @return array<string>
     */
    private function materializeColumnNames(Collection $columns, bool $translated = false): array
    {
        return $columns->map(fn ($column) => $this->materializeColumnName($column, $translated))->toArray();
    }

    /**
     * Build order query
     */
    private function buildOrdering(): void
    {
        $orderBy = $this->modelHasTranslations
            ? $this->materializeColumnName(
                $this->parseFullColumnName($this->orderBy),
                true,
            )
            : $this->orderBy;

        $this->query->orderBy($orderBy, $this->orderDirection);
    }

    /**
     * Build search query
     */
    private function buildSearch(): void
    {
        if (count($this->searchIn) === 0) {
            return;
        }

        $search = trim((string) $this->search, self::TRIMMED_CHARACTERS);
        if ($search === '') {
            return;
        }

        $tokens = new Collection(explode(' ', $search));

        $searchIn = (new Collection($this->searchIn))->map(fn (string $column) => $this->parseFullColumnName($column));

        // FIXME there is an issue, if you pass primary key as the only column to search in, it may not work properly

        $tokens->each(function (string $token) use ($searchIn): void {
            $this->query->where(function (Builder $query) use ($token, $searchIn): void {
                $searchIn->each(fn (array $column) => $this->searchColumn($query, $column, $token));
            });
        });
    }

    /**
     * The primary key matches only a whole number; any other column is searched with LIKE.
     */
    private function searchColumn(Builder $query, array $column, string $token): void
    {
        // FIXME try to find out how to customize this default behaviour
        if ($this->model->getKeyName() !== $column['column'] || $this->model->getTable() !== $column['table']) {
            $this->searchLike($query, $column, $token);

            return;
        }

        if (is_numeric($token) && $token === strval(intval($token))) {
            $query->orWhere($this->materializeColumnName($column, true), intval($token));
        }
    }

    private function searchLike(Builder $query, array $column, string $token): void
    {
        $connection = $this->databaseManager->connection();
        $wrapped = $connection->getQueryGrammar()->wrap($this->materializeColumnName($column, true));

        // `utf8mb4_unicode_ci` is both case- and accent-insensitive, so MySQL needs nothing
        // further. The CONVERT is not decorative: a collation is only valid for its own
        // character set, so applying it directly to, say, a utf8mb3 column raises
        // "COLLATION 'utf8mb4_unicode_ci' is not valid for CHARACTER SET 'utf8mb3'".
        // PostgreSQL's `ilike` only handles case, so accents need `unaccent()` on both
        // sides -- when the extension is installed.
        $sql = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => sprintf('CONVERT(%s USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE ?', $wrapped),
            // The CAST is required, not defensive: `unaccent()` only accepts text, so
            // without it searching a numeric or date column raises "No function matches
            // the given name and argument types". Bare `ILIKE` coerces those silently.
            'pgsql' => $this->hasUnaccent()
                ? sprintf('unaccent(CAST(%s AS TEXT)) ILIKE unaccent(?)', $wrapped)
                : sprintf('%s ILIKE ?', $wrapped),
            default => sprintf('%s LIKE ?', $wrapped),
        };

        $query->orWhereRaw($sql, ['%' . $token . '%']);
    }

    private function hasUnaccent(): bool
    {
        if ($this->unaccentAvailable === null) {
            $this->unaccentAvailable = $this->databaseManager->connection()
                ->selectOne("SELECT 1 AS present FROM pg_extension WHERE extname = 'unaccent'") !== null;
        }

        return $this->unaccentAvailable;
    }

    private function buildPaginationAndGetResult(Collection $columns): LengthAwarePaginator|Collection
    {
        if ($this->hasPagination) {
            $result = $this->query->paginate(
                $this->perPage,
                $this->materializeColumnNames($columns),
                $this->pageColumnName,
                $this->currentPage,
            )->withQueryString();
            $this->processResultCollection($result->getCollection());
        } else {
            $result = $this->query->get($this->materializeColumnNames($columns));
            $this->processResultCollection($result);
        }

        return $result;
    }
}
