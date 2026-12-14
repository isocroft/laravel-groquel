<?php

namespace Groquel\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * @INFO: Fixture model for the dependent-table and codec tests.
 */
class Comment extends Model
{
    protected $table = 'comments';

    protected $guarded = [];
}
