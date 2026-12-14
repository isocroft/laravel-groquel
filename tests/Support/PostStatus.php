<?php

namespace Groquel\Laravel\Tests\Support;

/**
 * @INFO: Fixture enum for the codec tests.
 */
enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
