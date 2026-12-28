<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

class BlogAndContactTest extends HotelTestCase
{
    private function makePost(User $author, array $attrs = []): Blog
    {
        return Blog::create(array_merge([
            'user_id' => $author->id,
            'title' => 'Post ' . uniqid(),
            'body' => 'Body',
            'status' => 'draft',
        ], $attrs));
    }

    // 1. Writes are checked against blog.* permissions --------------------

    public function test_guest_account_cannot_create_edit_or_delete_posts(): void
    {
        $guest = $this->staff('guest');
        $post = $this->makePost($this->staff('editor'), ['status' => 'published', 'published_at' => now()]);

        $this->actingAs($guest, 'sanctum');
        $this->postJson('/api/blogs', ['title' => 'Spam', 'body' => 'x', 'status' => 'published'])->assertForbidden();
        $this->patchJson("/api/blogs/{$post->id}", ['title' => 'Hacked'])->assertForbidden();
        $this->deleteJson("/api/blogs/{$post->id}")->assertForbidden();

        $this->assertSame(1, Blog::count());
        $this->assertNotSame('Hacked', $post->fresh()->title);
    }

    public function test_anonymous_visitor_cannot_write(): void
    {
        $this->postJson('/api/blogs', ['title' => 'x', 'body' => 'x'])->assertUnauthorized();
    }

    public function test_editor_manages_own_posts_only_and_admin_manages_any(): void
    {
        $editor = $this->staff('editor');
        $other = $this->staff('editor');
        $admin = $this->staff('admin');

        $id = $this->actingAs($editor, 'sanctum')
            ->postJson('/api/blogs', ['title' => 'Breakfast menu', 'body' => 'Eggs'])
            ->assertCreated()->assertJsonPath('status', 'draft')->json('id');

        $this->actingAs($other, 'sanctum');
        $this->patchJson("/api/blogs/{$id}", ['title' => 'Mine now'])->assertForbidden();
        $this->deleteJson("/api/blogs/{$id}")->assertForbidden();

        $this->actingAs($editor, 'sanctum')
            ->patchJson("/api/blogs/{$id}", ['title' => 'Breakfast menu 2027'])
            ->assertOk()->assertJsonPath('title', 'Breakfast menu 2027');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/blogs/{$id}", ['excerpt' => 'Edited by admin'])
            ->assertOk()->assertJsonPath('excerpt', 'Edited by admin');
    }

    public function test_publishing_requires_blog_publish(): void
    {
        Role::create(['name' => 'writer', 'guard_name' => 'web'])
            ->givePermissionTo(['blog.create', 'blog.edit-own']);
        $writer = User::factory()->create();
        $writer->assignRole('writer');

        $this->actingAs($writer, 'sanctum');
        $this->postJson('/api/blogs', ['title' => 'Live', 'body' => 'x', 'status' => 'published'])->assertForbidden();

        $id = $this->postJson('/api/blogs', ['title' => 'Draft', 'body' => 'x'])->assertCreated()->json('id');
        $this->patchJson("/api/blogs/{$id}", ['status' => 'published'])->assertForbidden();
        $this->patchJson("/api/blogs/{$id}", ['body' => 'Still a draft'])->assertOk()->assertJsonPath('status', 'draft');
    }

    // 2. Public search must not return drafts ------------------------------

    public function test_public_search_never_returns_drafts(): void
    {
        $editor = $this->staff('editor');
        $this->makePost($editor, ['title' => 'Pool reopening', 'status' => 'published', 'published_at' => now()]);
        $this->makePost($editor, ['title' => 'Secret pool plans', 'status' => 'draft']);
        $this->makePost($editor, ['title' => 'Other', 'excerpt' => 'pool party draft', 'status' => 'draft']);

        $this->getJson('/api/blogs?search=pool')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.title', 'Pool reopening');
    }

    // 3. Publishing through PATCH ------------------------------------------

    public function test_patch_publish_sets_published_at_once(): void
    {
        $editor = $this->staff('editor');
        $post = $this->makePost($editor);

        $this->actingAs($editor, 'sanctum')
            ->patchJson("/api/blogs/{$post->id}", ['status' => 'published'])
            ->assertOk()->assertJsonPath('status', 'published');

        $first = $post->fresh()->published_at;
        $this->assertNotNull($first);
        $this->getJson("/api/blogs/{$post->id}")->assertOk();

        $this->travel(2)->days();
        $this->patchJson("/api/blogs/{$post->id}", ['status' => 'draft'])->assertOk();
        $this->patchJson("/api/blogs/{$post->id}", ['status' => 'published'])->assertOk();

        $this->assertTrue($first->equalTo($post->fresh()->published_at));
    }

    // 4. Admin listing --------------------------------------------------------

    public function test_admin_list_includes_drafts_and_editors_see_their_own(): void
    {
        $editor = $this->staff('editor');
        $other = $this->staff('editor');
        $this->makePost($editor, ['title' => 'Mine draft']);
        $this->makePost($other, ['title' => 'Theirs', 'status' => 'published', 'published_at' => now()]);

        $this->actingAs($this->staff('owner'), 'sanctum')
            ->getJson('/api/admin/blogs')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/admin/blogs?status=draft')->assertOk()->assertJsonPath('total', 1);

        $this->actingAs($editor, 'sanctum')
            ->getJson('/api/admin/blogs')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.title', 'Mine draft');

        $this->actingAs($this->staff('guest'), 'sanctum')
            ->getJson('/api/admin/blogs')->assertForbidden();
    }

    // 5. Delete ----------------------------------------------------------------

    public function test_author_deletes_own_post_and_cover_is_removed(): void
    {
        Storage::fake('public');
        $editor = $this->staff('editor');

        $id = $this->actingAs($editor, 'sanctum')->post('/api/blogs', [
            'title' => 'With photo', 'body' => 'x',
            'cover_image' => UploadedFile::fake()->image('cover.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $cover = Blog::find($id)->cover_image;
        Storage::disk('public')->assertExists($cover);

        $this->deleteJson("/api/blogs/{$id}")->assertNoContent();

        $this->assertNull(Blog::find($id));
        Storage::disk('public')->assertMissing($cover);
    }

    // 6. Duplicate titles ------------------------------------------------------

    public function test_duplicate_titles_get_unique_slugs(): void
    {
        $this->actingAs($this->staff('editor'), 'sanctum');

        $slugs = collect(range(1, 3))->map(fn () => $this->postJson('/api/blogs', [
            'title' => 'Summer Offers', 'body' => 'x',
        ])->assertCreated()->json('slug'));

        $this->assertSame(['summer-offers', 'summer-offers-2', 'summer-offers-3'], $slugs->all());
    }

    // Contact form: time limit instead of one message ever ---------------------

    public function test_visitor_can_send_again_after_the_time_window(): void
    {
        config(['hotel.contact.max_messages' => 3, 'hotel.contact.window_minutes' => 60]);
        $msg = fn (string $email = 'ana@example.com') => ['name' => 'Ana', 'email' => $email, 'message' => 'Hi'];

        foreach (range(1, 3) as $i) {
            $this->postJson('/api/contacts', $msg())->assertCreated();
        }

        $this->postJson('/api/contacts', $msg())
            ->assertStatus(429)
            ->assertJsonPath('code', 'contact_limit')
            ->assertHeader('Retry-After');

        // Same email from another IP is still limited.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson('/api/contacts', $msg())->assertStatus(429);

        $this->travel(61)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->postJson('/api/contacts', $msg())->assertCreated();

        $this->assertSame(4, Contact::count());
    }

    public function test_signed_in_user_is_not_limited_by_the_visitor_rule(): void
    {
        config(['hotel.contact.max_messages' => 1]);
        $user = $this->staff('guest');

        $this->actingAs($user, 'sanctum');
        foreach (range(1, 3) as $i) {
            $this->postJson('/api/contacts', ['name' => 'G', 'email' => $user->email, 'message' => "Hi {$i}"])
                ->assertCreated()->assertJsonPath('user_id', $user->id);
        }
    }
}
