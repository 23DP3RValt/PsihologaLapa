<?php

namespace App\Http\Controllers\Api;

use App\Models\Event;
use App\Models\Psychologist;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Controller;

class EventController extends Controller
{
    public function index()
    {
        try {
            $actor = Auth::guard('sanctum')->user();
            $query = Event::with(['psychologist', 'client']);

            if ($actor instanceof Psychologist) {
                $query->where('psychologist_id', $actor->id);
            } elseif ($actor instanceof User) {
                $query->where(function ($query) use ($actor) {
                    $query->whereNull('client_id')
                        ->orWhere(function ($query) use ($actor) {
                            $query->where('client_id', $actor->id)->where('booking_status', 'approved');
                        });
                });
            } else {
                $query->whereNull('client_id');
            }

            $events = $query->get();
            return response()->json($events);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $actor = $request->user();
            if (! $actor instanceof Psychologist) {
                return response()->json(['error' => 'Only psychologists can create events.'], 403);
            }

            $validated = $request->validate([
                'title' => 'required|string|max:255',
                'event_type' => 'required|string|in:konsultacija,petijums',
                'start' => 'required|string',
                'end' => 'required|string',
                'description' => 'nullable|string',
                'color' => 'nullable|string'
            ]);

            try {
                $validated['start'] = $this->parseDate($validated['start']);
                $validated['end'] = $this->parseDate($validated['end']);
            } catch (\Exception $e) {
                \Log::error('Date parsing error: ' . $e->getMessage());
                return response()->json(['error' => 'Invalid date format: ' . $e->getMessage()], 422);
            }

            $validated['psychologist_id'] = $actor->id;
            $event = Event::create($validated);

            return response()->json($event, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            \Log::error('Event store error: ' . $e->getMessage());
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function signup(Request $request, $id)
    {
        try {
            $actor = $request->user();
            if (! $actor instanceof User) {
                return response()->json(['error' => 'Only clients can sign up for events.'], 403);
            }

            $validated = $request->validate([
                'client_note' => 'nullable|string',
            ]);

            $event = Event::findOrFail($id);
            if (! $event->booking_deadline || now()->gt(\Carbon\Carbon::parse($event->booking_deadline))) {
                return response()->json([
                    'error' => 'Nodarbībai jāpiesakās vismaz 2 dienas (48 stundas) pirms tās sākuma.',
                ], 422);
            }
            $reserved = Event::whereKey($event->id)->whereNull('client_id')->update([
                'client_id' => $actor->id,
                'client_note' => $validated['client_note'] ?? null,
                'booking_status' => 'pending',
            ]);
            if (! $reserved) {
                return response()->json(['error' => 'This event is already reserved.'], 409);
            }

            return response()->json($event->fresh());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            \Log::error('Event signup error: ' . $e->getMessage());
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function review(Request $request, $id)
    {
        $actor = $request->user();
        if (! $actor instanceof Psychologist) {
            return response()->json(['error' => 'Only psychologists can review bookings.'], 403);
        }

        $validated = $request->validate(['decision' => 'required|in:approved,rejected']);
        $event = Event::findOrFail($id);
        if ($event->psychologist_id !== $actor->id) {
            return response()->json(['error' => 'You can only review your own events.'], 403);
        }

        $changes = $validated['decision'] === 'approved'
            ? ['booking_status' => 'approved']
            : ['booking_status' => null, 'client_id' => null, 'client_note' => null];

        $updated = Event::whereKey($id)->where('booking_status', 'pending')
            ->whereNotNull('client_id')->update($changes);
        if (! $updated) {
            return response()->json(['error' => 'Šis pieteikums jau ir izskatīts.'], 409);
        }

        return response()->json($event->fresh());
    }

    public function update(Request $request, $id)
    {
        try {
            $actor = $request->user();
            if (! $actor instanceof Psychologist) {
                return response()->json(['error' => 'Only psychologists can update events.'], 403);
            }

            $validated = $request->validate([
                'title' => 'nullable|string|max:255',
                'event_type' => 'nullable|string|in:konsultacija,petijums',
                'start' => 'nullable|string',
                'end' => 'nullable|string',
                'description' => 'nullable|string',
                'color' => 'nullable|string'
            ]);

            if (isset($validated['start']) && $validated['start']) {
                $validated['start'] = $this->parseDate($validated['start']);
            }
            if (isset($validated['end']) && $validated['end']) {
                $validated['end'] = $this->parseDate($validated['end']);
            }

            $event = Event::findOrFail($id);
            if ($event->psychologist_id !== $actor->id) {
                return response()->json(['error' => 'You can only update your own events.'], 403);
            }

            $event->update(array_filter($validated));
            return response()->json($event);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, $id)
    {
        $actor = $request->user();
        if (! $actor instanceof Psychologist) {
            return response()->json(['error' => 'Only psychologists can delete events.'], 403);
        }

        $event = Event::findOrFail($id);
        if ($event->psychologist_id !== $actor->id) {
            return response()->json(['error' => 'You can only delete your own events.'], 403);
        }

        Event::destroy($id);
        return response()->json(['message' => 'Deleted']);
    }

    private function parseDate($date)
    {
        return \Carbon\Carbon::parse($date)->format('Y-m-d H:i:s');
    }

    private function getActor(Request $request): array
    {
        return [
            'role' => strtolower($request->header('X-User-Role', '')),
            'id' => intval($request->header('X-User-Id', 0)),
            'name' => $request->header('X-User-Name', ''),
        ];
    }
}
