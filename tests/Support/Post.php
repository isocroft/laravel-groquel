<?php

namespace Groquel\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * @INFO: Fixture model for the tests.
 */
class Post extends Model
{
    protected $table = 'posts';

    protected $guarded = [];

    public function comments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Comment::class);
    }
}
