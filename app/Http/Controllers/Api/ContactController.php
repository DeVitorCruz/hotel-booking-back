<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Contact;

class ContactController extends Controller
{

    /**
     * POST /contacts - submit a contact message.
     *
     * Signed-in users are linked by user_id and only limited by the route throttle.
     * Visitors without an account may send hotel.contact.max_messages messages per
     * hotel.contact.window_minutes, counted by IP address or email address.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email',
            'subject' => 'nullable|string|max:191',
            'message' => 'required|string|max:5000',
        ]);

        $user = auth('sanctum')->user();

        if ($user) {
            $data['user_id'] = $user->id;
        } else {
            $ip = $request->ip();
            $max = max(1, (int) config('hotel.contact.max_messages', 3));
            $window = max(1, (int) config('hotel.contact.window_minutes', 60));

            $recent = Contact::whereNull('user_id')
                ->where('created_at', '>=', now()->subMinutes($window))
                ->where(fn ($q) => $q->where('ip_address', $ip)->orWhere('email', $data['email']))
                ->orderBy('created_at')
                ->get(['created_at']);

            if ($recent->count() >= $max) {
                // A slot frees up when the oldest counted message leaves the window.
                $freesAt = $recent[$recent->count() - $max]->created_at->copy()->addMinutes($window);
                $retryAfter = max(1, (int) ceil(now()->diffInSeconds($freesAt)));

                return response()->json([
                    'message' => 'You have sent several messages recently. Please try again in '
                        . (int) ceil($retryAfter / 60) . ' minute(s).',
                    'code' => 'contact_limit',
                    'retry_after' => $retryAfter,
                ], 429)->header('Retry-After', (string) $retryAfter);
            }

            $data['ip_address'] = $ip;
            $data['session_token'] = hash('sha256', $ip . '|' . $request->userAgent());
        }

        return response()->json(Contact::create($data), 201);
    }

    /**
     * GET /admin/contacts - list all messages (admin/owner)
     * 
     * @param Request $request user request to list all messages
     */
    public function index(Request $request)
    {
        return response()->json(
            Contact::with('user:id,name,email')
                ->when($request->status, fn($q, $s) => 
                $q->where('status', $s))->latest()->paginate(20)
        );
    }


    /**
     * GET /admin/contacts/{contact} - view single message, mark as read
     * 
     * @param  Contact      $contact single message to view
     * @return JsonResponse 200 ok contact message retrieve successfully
     */
    public function show(Contact $contact): JsonResponse
    {
        if ($contact->status === 'unread') {
            $contact->update(['status' => 'read']);
        }

        return response()->json($contact->load('user:id,name,email'));
    }

    /**
     * PATCH /admin/contacts/{contact} - update status (admin/owner)
     * 
     * @param  Request $request privileged user request to update contact message
     * @param  Contact $contact contact message to update
     * @return JsonResponse 200 ok the request message successfully delivered 
     */
    public function update(Request $request, Contact $contact): JsonResponse 
    {
        $contact->update($request->validate([
            'status' => 'required|in:unread,read,replied',
        ]));

        return response()->json($contact);
    }

    /**
     * DELETE /admin/contacts/{contact} - delete (admin/owner)
     * 
     * @param  Contact      $contact contact message to be deleted
     * @return JsonResponse 204 contact successfully deleted without message
     */
    public function destroy(Contact $contact): JsonResponse 
    {
        $contact->delete();

        return response()->json(null, 204);
    }
}
