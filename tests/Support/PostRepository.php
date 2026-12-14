<?php

namespace Groquel\Laravel\Tests\Support;

use Closure;

use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\QueryRepository\SQLDatabaseTableRepository;

/**
 * @INFO: Concrete repository fixture, shaped like the README's UserManagement example.
 */
final class PostRepository extends SQLDatabaseTableRepository
{
    public function getRootModelFullClassName(): string
    {
        return Post::class;
    }

    /**
     * Published posts first, then a callback query that depends on them.
     *
     * @return array
     */
    public function publishedThenOthers(): array
    {
        $published = $this->addWhereClause($this->getQueryBuilder(), ['status', '=', 'published']);
        $this->executeGetOnQuery($published->orderBy('id'))->setQueryKey('posts.published.v1');

        $this->executeGetOnQuery(function (array $previousResults) {
            return $this->getQueryBuilder()
                ->whereNotIn('id', $previousResults['posts.published.v1']->pluck('id')->all())
                ->orderBy('id');
        })->setQueryKey('posts.others.v1');

        return $this->executeAllAndReturnResults();
    }

    public function countWhere(?Closure $where = null): EloquentQueryBuilderTask
    {
        return $this->executeCountOnQuery(
            $this->addWhereClauses($this->getQueryBuilder(), $where)
        );
    }

    public function runAll(): array
    {
        return $this->executeAllAndReturnResults();
    }

    public function lastSql(): string
    {
        return $this->getLastExecutedSQLQueryAsString();
    }
}
