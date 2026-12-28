<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Blog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Blog posts.
 *
 * Public: published posts only. Writes are checked against permissions:
 *   blog.create                  create a post (as draft)
 *   blog.publish                 set status=published (on create or update)
 *   blog.edit-own / edit-any     update own / anyone's post
 *   blog.delete-own / delete-any delete own / anyone's post
 * Owner and admin hold every permission; editor holds the "own" ones plus publish;
 * guest holds none of them.
 */
class BlogController extends Controller
{
    /**
     * GET /blogs - public listing (published only), optional ?search=.
     */
    public function index(Request $request): JsonResponse
    {
        $blogs = Blog::with('author:id,name')
            ->where('status', 'published')
            // Grouped so the OR can't escape the status filter and leak drafts.
            ->when($request->search, fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('title', 'like', "%{$s}%")
                ->orWhere('excerpt', 'like', "%{$s}%")))
            ->latest('published_at')
            ->paginate(12);

        return response()->json($blogs);
    }

    /**
     * GET /blogs/{blog} - public single post; 404 unless published.
     */
    public function show(Blog $blog): JsonResponse
    {
        if (! $blog->isPublished()) {
            return response()->json(['message' => 'Post not found.'], 404);
        }

        return response()->json($blog->load('author:id,name'));
    }

    /**
     * POST /blogs - create a post. 403 without blog.create, or without
     * blog.publish when status=published.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->can('blog.create')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'title' => 'required|string|max:191',
            'excerpt' => 'nullable|string|max:191',
            'body' => 'required|string',
            'cover_image' => 'nullable|image|max:4096',
            'status' => 'nullable|in:draft,published',
        ]);

        $data['status'] = $data['status'] ?? 'draft';

        if ($data['status'] === 'published' && ! $user->can('blog.publish')) {
            return $this->forbidden('You are not allowed to publish posts.');
        }

        $data['user_id'] = $user->id;
        $data['slug'] = Blog::uniqueSlug($data['title']);

        if ($request->hasFile('cover_image')) {
            $data['cover_image'] = $request->file('cover_image')->store('blogs', 'public');
        }

        if ($data['status'] === 'published') {
            $data['published_at'] = now();
        }

        return response()->json(Blog::create($data)->load('author:id,name'), 201);
    }

    /**
     * PATCH /blogs/{blog} - update a post. Needs blog.edit-any, or blog.edit-own
     * on one's own post; publishing also needs blog.publish. The slug is kept
     * when the title changes so existing links keep working.
     */
    public function update(Request $request, Blog $blog): JsonResponse
    {
        $user = $request->user();

        if (! $this->allowed($user, $blog, 'blog.edit-any', 'blog.edit-own')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'title' => 'sometimes|string|max:191',
            'excerpt' => 'nullable|string|max:191',
            'body' => 'sometimes|string',
            'cover_image' => 'nullable|image|max:4096',
            'status' => 'nullable|in:draft,published',
        ]);

        $publishing = ($data['status'] ?? null) === 'published' && ! $blog->isPublished();

        if ($publishing && ! $user->can('blog.publish')) {
            return $this->forbidden('You are not allowed to publish posts.');
        }

        if (array_key_exists('status', $data) && $data['status'] === null) {
            unset($data['status']);
        }

        if ($request->hasFile('cover_image')) {
            $old = $blog->cover_image;
            $data['cover_image'] = $request->file('cover_image')->store('blogs', 'public');
            $this->deleteCover($old);
        }

        // First publication sets the date; republishing keeps the original one.
        if ($publishing && $blog->published_at === null) {
            $data['published_at'] = now();
        }

        $blog->update($data);

        return response()->json($blog->fresh('author:id,name'));
    }

    /**
     * DELETE /blogs/{blog} - needs blog.delete-any, or blog.delete-own on one's own post.
     */
    public function destroy(Request $request, Blog $blog): JsonResponse
    {
        if (! $this->allowed($request->user(), $blog, 'blog.delete-any', 'blog.delete-own')) {
            return $this->forbidden();
        }

        $cover = $blog->cover_image;
        $blog->delete();
        $this->deleteCover($cover);

        return response()->json(null, 204);
    }

    /**
     * GET /admin/blogs - posts including drafts, optional ?status=.
     * blog.edit-any sees every post; blog.edit-own sees only their own.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $user = $request->user();

        $blogs = Blog::with('author:id,name')
            ->unless($user->can('blog.edit-any'), fn ($q) => $q->where('user_id', $user->id))
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->paginate(20);

        return response()->json($blogs);
    }

    private function allowed(User $user, Blog $blog, string $anyPermission, string $ownPermission): bool
    {
        return $user->can($anyPermission)
            || ($user->can($ownPermission) && (int) $blog->user_id === (int) $user->id);
    }

    private function forbidden(string $message = 'Unauthorized.'): JsonResponse
    {
        return response()->json(['message' => $message], 403);
    }

    private function deleteCover(?string $path): void
    {
        if ($path && ! Str::startsWith($path, ['http://', 'https://'])) {
            Storage::disk('public')->delete($path);
        }
    }
}
