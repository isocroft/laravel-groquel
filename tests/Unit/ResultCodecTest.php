<?php

namespace Groquel\Laravel\Tests\Unit;

use DateTimeImmutable;
use RuntimeException;
use stdClass;

use Groquel\Laravel\Idempotency\ResultCodec;
use Groquel\Laravel\Tests\Support\Comment;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;
use Groquel\Laravel\Tests\Support\Post;
use Groquel\Laravel\Tests\Support\PostStatus;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: A replayed idempotent result must have the same PHP type as the first one.
 */
#[CoversClass(ResultCodec::class)]
final class ResultCodecTest extends TestCase
{
    use InteractsWithLaravelServices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();
        $this->createPostsTable();
        $this->createCommentsTable();
    }

    protected function tearDown(): void
    {
        $this->releaseLaravelServices();

        parent::tearDown();
    }

    private function roundTrip(mixed $value): mixed
    {
        return ResultCodec::decode(ResultCodec::encode($value));
    }

    #[Test]
    public function scalars_and_arrays_keep_their_types_and_keys(): void
    {
        $this->assertSame(3, $this->roundTrip(3));
        $this->assertSame(2.0, $this->roundTrip(2.0));
        $this->assertSame('3', $this->roundTrip('3'));
        $this->assertTrue($this->roundTrip(true));
        $this->assertNull($this->roundTrip(null));
        $this->assertSame([5 => 'a', 'b' => [1, 2]], $this->roundTrip([5 => 'a', 'b' => [1, 2]]));
    }

    #[Test]
    public function a_model_comes_back_as_the_same_persisted_model_with_its_relations(): void
    {
        $post = Post::query()->create(['title' => 'Hello']);
        $post->comments()->create(['body' => 'First!']);
        $post->load('comments');

        $replayed = $this->roundTrip($post);

        $this->assertInstanceOf(Post::class, $replayed);
        $this->assertTrue($replayed->exists);
        $this->assertSame($post->getAttributes(), $replayed->getAttributes());
        $this->assertInstanceOf(EloquentCollection::class, $replayed->comments);
        $this->assertInstanceOf(Comment::class, $replayed->comments->first());
        $this->assertSame('First!', $replayed->comments->first()->body);
    }

    #[Test]
    public function collections_keep_their_class(): void
    {
        Post::query()->create(['title' => 'A']);

        $eloquent = $this->roundTrip(Post::query()->get());
        $support = $this->roundTrip(collect(['x' => 1]));
        $rows = $this->roundTrip(DB::table('posts')->get());

        $this->assertInstanceOf(EloquentCollection::class, $eloquent);
        $this->assertInstanceOf(Post::class, $eloquent->first());
        $this->assertSame(Collection::class, get_class($support));
        $this->assertSame(['x' => 1], $support->all());
        $this->assertInstanceOf(stdClass::class, $rows->first());
        $this->assertSame('A', $rows->first()->title);
    }

    #[Test]
    public function dates_and_enums_are_rebuilt(): void
    {
        $carbon = Carbon::parse('2026-12-14 10:30:00.123456', 'UTC');
        $immutable = new DateTimeImmutable('2026-12-14T10:30:00+01:00');

        $this->assertTrue($carbon->equalTo($this->roundTrip($carbon)));
        $this->assertInstanceOf(Carbon::class, $this->roundTrip($carbon));
        $this->assertEquals($immutable, $this->roundTrip($immutable));
        $this->assertSame(PostStatus::Published, $this->roundTrip(PostStatus::Published));
    }

    #[Test]
    public function rows_stored_before_the_envelope_still_decode(): void
    {
        $legacy = ResultCodec::decode('{"id":1,"title":"Old"}');

        $this->assertInstanceOf(stdClass::class, $legacy);
        $this->assertSame('Old', $legacy->title);
    }

    #[Test]
    public function unexpected_classes_are_not_instantiated(): void
    {
        $tampered = json_encode([
            '__groquel' => 1,
            'value' => ['t' => 'model', 'c' => DateTimeImmutable::class, 'conn' => null, 'exists' => true, 'a' => [], 'r' => []],
        ]);

        $this->expectException(RuntimeException::class);

        ResultCodec::decode($tampered);
    }
}
