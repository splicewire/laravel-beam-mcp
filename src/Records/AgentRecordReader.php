<?php

namespace Splicewire\Beam\Mcp\Records;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Agreements\RequirementAdmission;
use Splicewire\Beam\Authorization\ResourceReadGuard;
use Splicewire\Beam\Particle\Agent\AgentRecordCatalog;
use Splicewire\Beam\Particle\Backing\EnrichesProjectedRecords;
use Splicewire\Beam\Particle\Backing\ProjectsPayload;
use Splicewire\Beam\Particle\Backing\QueriesRecords;
use Splicewire\Beam\Particle\Backing\UsesActorOwnership;
use Splicewire\Beam\Particle\Contribution\ContributionProjector;
use Splicewire\Beam\Particle\Contribution\ResourceContributionRegistry;
use Splicewire\Beam\Particle\DetachedRequest;
use Splicewire\Beam\Particle\ParticleListQuery;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Particle\Subject\ResourceRecordLookup;
use Splicewire\Beam\Read\Contracts\ParticleHydrator;
use Splicewire\Beam\Read\ReadContext;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Reads records for `read_records` (ai-maturity-angle 10, ticket 01 Rulings 5, 7 and 8). It composes beam core's own
 * read path, the one the HTTP record show and list take, for an actor that is always passed in, through a
 * {@see DetachedRequest} so no ambient route or request is read:
 *
 *   1. offered: {@see AgentRecordCatalog::describe()} lists the type for this actor with read access;
 *   2. admitted: {@see ResourceReadGuard::inspectReadFor()} for the actor. A denial is refused, and the read never
 *      falls to the public floor (`publicProjection` is always false);
 *   3. row scope: a page is {@see ParticleListQuery::forList()}, the HTTP list's query (scope, filters, includes,
 *      order); one record is {@see ResourceRecordLookup::within()} over the backing's query, as the HTTP show finds it;
 *   4. one record also meets the model's `view` policy for the actor, or for an actor-owned backing the read guard
 *      above, as the HTTP show does;
 *   5. agreements: {@see RequirementAdmission} for the resource's read behavior, where the HTTP read asks it;
 *   6. projection: the HTTP read's own order (`project:`, else the read Data or the backing's payload, else the
 *      hydrator), then the contribution fold, then the backing's enrichment.
 *
 * A backing that only streams, or that resolves records without a query, is refused by name: the first has no row
 * query to scope, and the second no list. Every refusal is a {@see RecordReadRefused} the tool returns as an error.
 */
class AgentRecordReader
{
    /** The most records one page returns (Ruling 5). */
    public const PER_PAGE = 25;

    public function __construct(
        protected ParticleResourceRegistry $resources,
        protected AgentRecordCatalog $catalog,
        protected ParticleListQuery $lists,
        protected ParticleHydrator $hydrator,
        protected RequirementAdmission $requirements,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $include
     * @return array{type: string, record: array<string, mixed>}|array{type: string, records: list<array<string, mixed>>, page: int, next: int|null}
     *
     * @throws RecordReadRefused
     */
    public function read(?Authenticatable $actor, string $type, ?string $id = null, array $filters = [], array $include = [], int $page = 1): array
    {
        if ($actor === null) {
            throw RecordReadRefused::noMember();
        }

        $entry = $this->catalog->describe($actor, $type);
        $resource = $this->resources->find($type);

        if ($entry === null || $resource === null || ($entry['access'] ?? 'none') === 'none') {
            throw RecordReadRefused::notOffered($type);
        }

        $this->checkIncludes($resource, $include);

        $request = DetachedRequest::for([], $actor);
        $request->query->replace(array_filter([
            'filter' => $filters === [] ? null : $filters,
            'page' => $id === null ? max(1, $page) : null,
        ], fn (mixed $value): bool => $value !== null));

        if (ResourceReadGuard::forApp()->inspectReadFor($resource, $request, $actor)->denied()) {
            throw RecordReadRefused::notReadable($type);
        }

        $request->attributes->set(ReadContext::class, new ReadContext(actor: $actor, publicProjection: false, resource: $resource->key));

        try {
            return $id === null
                ? $this->page($resource, $actor, $request, $filters, max(1, $page))
                : $this->one($resource, $actor, $request, $id, $filters);
        } catch (ModelNotFoundException) {
            throw RecordReadRefused::notFound($type, (string) $id);
        } catch (AuthorizationException) {
            throw RecordReadRefused::notReadable($type);
        } catch (ValidationException $e) {
            throw RecordReadRefused::invalid($type, $e->getMessage());
        } catch (HttpExceptionInterface $e) {
            throw $e->getStatusCode() === 404 && $id !== null
                ? RecordReadRefused::notFound($type, $id)
                : RecordReadRefused::invalid($type, $e->getMessage() !== '' ? $e->getMessage() : 'HTTP '.$e->getStatusCode());
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{type: string, records: list<array<string, mixed>>, page: int, next: int|null}
     */
    protected function page(ParticleResource $resource, Authenticatable $actor, DetachedRequest $request, array $filters, int $page): array
    {
        $this->queryable($resource, $request);
        $this->admit($resource, $actor, null);

        $paginator = $this->lists->forList($resource, $filters, $request)->paginate(self::PER_PAGE, ['*'], 'page', $page);
        $ctx = $this->context(ReadContext::list($resource->includes, $actor), $resource);

        $records = array_map(fn (Model $model): Data => $this->project($resource, $model, $ctx, $filters), $paginator->items());

        return [
            'type' => $resource->key,
            'records' => array_values(array_map($this->wire(...), $this->enrich($resource, $records, $actor))),
            'page' => $paginator->currentPage(),
            'next' => $paginator->hasMorePages() ? $paginator->currentPage() + 1 : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{type: string, record: array<string, mixed>}
     */
    protected function one(ParticleResource $resource, Authenticatable $actor, DetachedRequest $request, string $id, array $filters): array
    {
        $backing = $this->queryable($resource, $request);
        $query = $this->lists->publicScoped($backing->query([]), $resource, $request);
        $model = (new ResourceRecordLookup)->within($resource, $query, $id);

        // The HTTP show's record check: an actor-owned backing is decided by the read guard already asked; any other
        // record meets its model's `view` policy. A refusal stays a refusal here, never the public floor.
        if (! $backing instanceof UsesActorOwnership && Gate::forUser($actor)->inspect('view', $model)->denied()) {
            throw RecordReadRefused::notReadable($resource->key);
        }

        $this->admit($resource, $actor, $model);

        $model->refresh();
        if ($resource->includes !== []) {
            $model->load($resource->includes);
        }

        $ctx = $this->context(ReadContext::detail($resource->includes, $actor), $resource);
        $records = $this->enrich($resource, [$this->project($resource, $model, $ctx, $filters)], $actor);

        return ['type' => $resource->key, 'record' => $this->wire($records[0])];
    }

    /** The backing's row query, or a refusal naming why this backing cannot be read here. */
    protected function queryable(ParticleResource $resource, DetachedRequest $request): QueriesRecords
    {
        $backing = $resource->backing($request);

        if (! $backing instanceof QueriesRecords) {
            throw RecordReadRefused::unservable($resource->key, 'its records are not held in a queryable store.');
        }

        return $backing;
    }

    protected function admit(ParticleResource $resource, Authenticatable $actor, ?Model $subject): void
    {
        $refusal = $this->requirements->inspect(
            $actor,
            $resource->readBehavior(),
            $subject,
            [],
            is_string($resource->input) ? $resource->input : null,
        );

        if ($refusal !== null) {
            throw RecordReadRefused::requirements($resource->key, $refusal->toArray());
        }
    }

    protected function context(ReadContext $ctx, ParticleResource $resource): ReadContext
    {
        $ctx->publicProjection = false;
        $ctx->resource = $resource->key;

        return $ctx;
    }

    /**
     * The HTTP read's projection for a signed-in reader who is not on the public floor, then the contribution fold.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function project(ParticleResource $resource, Model $model, ReadContext $ctx, array $filters): Data
    {
        $data = $resource->project !== null
            ? ($resource->project)($model)
            : ($resource->data !== null
                ? ($resource->backing() instanceof ProjectsPayload
                    ? $resource->backing()::project($resource, $model)
                    : $resource->data::from($model))
                : $this->hydrator->project($model, $ctx));

        $contributions = new ContributionProjector(
            app()->bound(ResourceContributionRegistry::class) ? app(ResourceContributionRegistry::class) : new ResourceContributionRegistry
        );

        return $contributions->apply($resource->key, $data, $model, $ctx, $filters);
    }

    /**
     * @param  list<Data>  $records
     * @return list<mixed>
     */
    protected function enrich(ParticleResource $resource, array $records, Authenticatable $actor): array
    {
        $backing = $resource->backing();

        return $backing instanceof EnrichesProjectedRecords ? array_values($backing->enrich($records, $actor)) : $records;
    }

    /** @return array<string, mixed> a record as the HTTP envelope serializes it */
    protected function wire(mixed $record): array
    {
        return (array) json_decode((string) json_encode($record), true);
    }

    /** @param  list<string>  $include */
    protected function checkIncludes(ParticleResource $resource, array $include): void
    {
        $declared = [];
        foreach ($resource->includes as $key => $value) {
            $declared[] = is_int($key) ? (string) $value : (string) $key;
        }

        $unknown = array_values(array_diff($include, $declared));

        if ($unknown !== []) {
            throw RecordReadRefused::unknownIncludes($resource->key, $unknown, $declared);
        }
    }
}
