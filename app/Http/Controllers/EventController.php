<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Event;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    private function generateUniqueSlug(string $title, ?int $ignoreEventId = null): string
    {
        $baseSlug = Str::slug($title) ?: 'event';
        $slug = $baseSlug;
        $counter = 2;

        while (
            Event::where('slug', $slug)
                ->when($ignoreEventId, fn ($q) => $q->where('event_id', '!=', $ignoreEventId))
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    private function activeRegistrationsCountConstraint(): array
    {
        return [
            'registrations' => function ($q) {
                $q->whereIn('status', ['pending', 'pending_payment', 'approved', 'paid']);
            },
        ];
    }

    private function findEventByIdOrSlug(string $identifier): ?Event
    {
        $query = Event::with(['organizer', 'category', 'presales'])
            ->withCount($this->activeRegistrationsCountConstraint())
            ->withSum($this->activeRegistrationsCountConstraint(), 'quantity');

        if (ctype_digit($identifier)) {
            return $query->where('event_id', (int) $identifier)->first();
        }

        return $query->where('slug', $identifier)->first();
    }

    private function isMusicCategory(int $categoryId): bool
    {
        $category = Category::find($categoryId);
        if (!$category) {
            return false;
        }

        $name = strtolower($category->category_name);
        return str_contains($name, 'musik') || str_contains($name, 'music');
    }

    private function decodePresalesInput(Request $request): void
    {
        if (!$request->has('presales')) {
            return;
        }

        $rawPresales = $request->input('presales');

        if ($rawPresales === '' || $rawPresales === 'null' || $rawPresales === null) {
            $request->merge(['presales' => null]);
            return;
        }

        if (is_string($rawPresales)) {
            $decoded = json_decode($rawPresales, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $request->merge(['presales' => $decoded]);
            }
        }
    }

    private function validatePresalesBusinessRules(array $presales, string $eventDatetime, int $eventQuota): void
    {
        if (empty($presales)) {
            return;
        }

        $eventTime = Carbon::parse($eventDatetime);
        $intervals = [];

        foreach ($presales as $index => $tier) {
            $start = Carbon::parse($tier['starts_at']);
            $end = Carbon::parse($tier['ends_at']);
            $tierName = $tier['name'] ?? ('Presale #' . ($index + 1));

            if ($end->gt($eventTime)) {
                throw ValidationException::withMessages([
                    "presales.{$index}.ends_at" => ["Waktu berakhir {$tierName} tidak boleh melewati jadwal acara."],
                ]);
            }

            if (!empty($tier['quota']) && (int) $tier['quota'] > $eventQuota) {
                throw ValidationException::withMessages([
                    "presales.{$index}.quota" => ["Kuota {$tierName} ({$tier['quota']}) tidak boleh melebihi kuota utama acara ({$eventQuota})."],
                ]);
            }

            foreach ($intervals as $prev) {
                if ($start->lt($prev['end']) && $end->gt($prev['start'])) {
                    throw ValidationException::withMessages([
                        "presales.{$index}.starts_at" => ["Jadwal {$tierName} bertabrakan dengan sesi {$prev['name']}."],
                    ]);
                }
            }

            $intervals[] = [
                'name' => $tierName,
                'start' => $start,
                'end' => $end,
            ];
        }
    }

    public function index(Request $request)
    {
        self::expireOverdueRegistrations();
        $user = $request->user('sanctum');

        $query = Event::with(['organizer', 'category', 'presales'])
            ->withCount($this->activeRegistrationsCountConstraint())
            ->withSum($this->activeRegistrationsCountConstraint(), 'quantity')
            ->orderByDesc('event_id');

        if ($request->boolean('manage') && $user && in_array((int) $user->role_id, [1, 2], true)) {
            if ((int) $user->role_id === 2) {
                $query->where('organizer_id', $user->user_id);
            }
        } else {
            $query->whereIn('status', ['published', 'ongoing']);
        }

        return response()->json($query->get());
    }

    public function store(Request $request)
    {
        $this->decodePresalesInput($request);
        $user = $request->user();

        $request->validate([
            'organizer_id' => 'nullable|exists:users,user_id',
            'category_id' => 'required|exists:categories,category_id',
            'title' => 'required|string|max:100',
            'description' => 'nullable|string',
            'price' => 'nullable|integer|min:0',
            'images' => 'nullable|array|max:6',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
            'poster' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'event_datetime' => 'required|date_format:Y-m-d H:i:s',
            'quota' => 'required|integer|min:1',
            'status' => 'nullable|in:draft,published,ongoing,completed,cancelled',
            'presales' => 'nullable|array',
            'presales.*.name' => 'required_with:presales|string|max:100',
            'presales.*.price' => 'required_with:presales|integer|min:0',
            'presales.*.starts_at' => 'required_with:presales|date_format:Y-m-d H:i:s',
            'presales.*.ends_at' => 'required_with:presales|date_format:Y-m-d H:i:s|after:presales.*.starts_at',
            'presales.*.quota' => 'nullable|integer|min:1',
        ]);

        if ($this->isMusicCategory((int) $request->category_id) && is_array($request->presales)) {
            $this->validatePresalesBusinessRules(
                $request->presales,
                $request->event_datetime,
                (int) $request->quota
            );
        }

        $organizerId = (int) $user->role_id === 1 && $request->filled('organizer_id')
            ? $request->organizer_id
            : $user->user_id;

        $imagePaths = [];
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $file) {
                $imagePaths[] = $file->store('posters', 'public');
            }
        } elseif ($request->hasFile('poster')) {
            $imagePaths[] = $request->file('poster')->store('posters', 'public');
        }

        try {
            $event = DB::transaction(function () use ($request, $organizerId, $imagePaths) {
                $event = Event::create([
                    'organizer_id' => $organizerId,
                    'category_id' => $request->category_id,
                    'title' => $request->title,
                    'slug' => $this->generateUniqueSlug($request->title),
                    'description' => $request->description,
                    'price' => $request->input('price', 0),
                    'images' => !empty($imagePaths) ? $imagePaths : null,
                    'event_datetime' => $request->event_datetime,
                    'quota' => $request->quota,
                    'status' => $request->status ?? 'draft',
                ]);

                if ($this->isMusicCategory((int) $request->category_id) && is_array($request->presales)) {
                    foreach ($request->presales as $tier) {
                        $event->presales()->create([
                            'name' => $tier['name'],
                            'price' => (int) $tier['price'],
                            'starts_at' => $tier['starts_at'],
                            'ends_at' => $tier['ends_at'],
                            'quota' => !empty($tier['quota']) ? (int) $tier['quota'] : null,
                        ]);
                    }
                }

                return $event;
            });

            return response()->json($event->load(['organizer', 'category', 'presales']), 201);
        } catch (\Throwable $e) {
            foreach ($imagePaths as $path) {
                if ($path && Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            }
            throw $e;
        }
    }

    public function show(Request $request, string $event)
    {
        self::expireOverdueRegistrations();

        $item = $this->findEventByIdOrSlug($event);

        if (!$item) {
            return response()->json([
                'message' => 'Acara tidak ditemukan.',
            ], 404);
        }

        $user = $request->user('sanctum');
        $isOwnerOrAdmin = $user && (
            (int) $user->role_id === 1 ||
            (int) $user->user_id === (int) $item->organizer_id
        );

        if (strtolower((string) $item->status) === 'draft' && !$isOwnerOrAdmin) {
            return response()->json([
                'message' => 'Acara belum dipublikasikan.',
            ], 404);
        }

        $activeStatuses = ['pending', 'pending_payment', 'approved', 'paid'];
        $bookedTickets = (int) ($item->registrations_sum_quantity ?? 0);

        $item->remaining_quota = max(0, (int) $item->quota - $bookedTickets);

        if ($user) {
            $userBooked = (int) DB::table('registrations')
                ->where('event_id', $item->event_id)
                ->where('user_id', $user->user_id)
                ->whereIn('status', $activeStatuses)
                ->sum('quantity');

            $item->user_booked_tickets = $userBooked;
            $item->user_remaining_limit = max(0, 5 - $userBooked);
        }

        return response()->json($item);
    }

    public function update(Request $request, string $id)
    {
        $this->decodePresalesInput($request);
        $event = $this->findEventByIdOrSlug($id);

        if (!$event) {
            return response()->json(['message' => 'Event not found'], 404);
        }

        $user = $request->user();
        if ((int) $user->role_id !== 1 && (int) $event->organizer_id !== (int) $user->user_id) {
            return response()->json([
                'message' => 'Akses ditolak. Anda hanya dapat mengubah acara milik Anda sendiri.',
            ], 403);
        }

        $request->validate([
            'category_id' => 'required|exists:categories,category_id',
            'title' => 'required|string|max:100',
            'description' => 'nullable|string',
            'price' => 'nullable|integer|min:0',
            'existing_images' => 'nullable|array',
            'existing_images.*' => 'string',
            'images' => 'nullable|array|max:6',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
            'poster' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'remove_poster' => 'nullable|boolean',
            'event_datetime' => 'required|date_format:Y-m-d H:i:s',
            'quota' => 'required|integer|min:1',
            'status' => 'nullable|in:draft,published,ongoing,completed,cancelled',
            'presales' => 'nullable|array',
            'presales.*.name' => 'required_with:presales|string|max:100',
            'presales.*.price' => 'required_with:presales|integer|min:0',
            'presales.*.starts_at' => 'required_with:presales|date_format:Y-m-d H:i:s',
            'presales.*.ends_at' => 'required_with:presales|date_format:Y-m-d H:i:s|after:presales.*.starts_at',
            'presales.*.quota' => 'nullable|integer|min:1',
        ]);

        self::expireOverdueRegistrations($event->event_id);

        $currentStatus = strtolower($event->status);
        if (in_array($currentStatus, ['completed', 'cancelled'], true)) {
            return response()->json([
                'message' => 'Acara yang sudah selesai (Completed) atau dibatalkan (Cancelled) bersifat final dan tidak dapat diubah lagi.',
            ], 422);
        }

        $soldTickets = (int) $event->registrations()
            ->whereIn('status', ['pending', 'pending_payment', 'approved', 'paid'])
            ->sum('quantity');

        if ((int) $request->quota < $soldTickets) {
            return response()->json([
                'message' => "Kuota tidak dapat dikurangi menjadi {$request->quota} karena sudah ada {$soldTickets} tiket yang dipesan/terjual.",
            ], 422);
        }

        $newStatus = strtolower($request->input('status', $currentStatus));
        $this->validateStatusTransition($currentStatus, $newStatus, $soldTickets);

        if ($soldTickets > 0) {
            if ((int) $request->category_id !== (int) $event->category_id) {
                return response()->json([
                    'message' => 'Kategori acara tidak dapat diubah karena sudah ada peserta yang mendaftar.',
                ], 422);
            }

            $oldDatetime = Carbon::parse($event->event_datetime)->format('Y-m-d H:i:s');
            $newDatetime = Carbon::parse($request->event_datetime)->format('Y-m-d H:i:s');
            if ($oldDatetime !==$newDatetime) {
                return response()->json([
                    'message' => 'Jadwal acara tidak dapat diubah karena sudah ada tiket yang dipesan/terjual.',
                ], 422);
            }
        }

        if ($this->isMusicCategory((int)$request->category_id) && is_array($request->presales)) {$this->validatePresalesBusinessRules(
                $request->presales,$request->event_datetime,
                (int) $request->quota
            );
        }

        $oldImages = is_array($event->images) ?$event->images : [];
        $keptImages =$oldImages;

        if ($request->has('existing_images') ||$request->boolean('sync_images')) {
            $requestedKeep =$request->input('existing_images', []);
            $keptImages = array_values(array_intersect($oldImages, is_array($requestedKeep) ?$requestedKeep : []));
        } elseif ($request->boolean('remove_poster') && !$request->hasFile('poster') && !$request->hasFile('images')) {$keptImages = [];
        } elseif ($request->hasFile('poster')) {$keptImages = [];
        }

        $newImages = [];
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as$file) {
                $newImages[] =$file->store('posters', 'public');
            }
        } elseif ($request->hasFile('poster')) {
            $newImages[] =$request->file('poster')->store('posters', 'public');
        }

        $finalImages = array_values(array_merge($keptImages,$newImages));

        $slug = $event->title !==$request->title
            ? $this->generateUniqueSlug($request->title,$event->event_id)
            : $event->slug;

        try {
            DB::transaction(function () use ($request, $event,$slug, $finalImages) {$event->update([
                    'category_id' => $request->category_id,
                    'title' => $request->title,
                    'slug' => $slug,
                    'description' => $request->has('description') ? $request->description :$event->description,
                    'price' => $request->has('price') ? $request->input('price', 0) :$event->price,
                    'images' => !empty($finalImages) ?$finalImages : null,
                    'event_datetime' => $request->event_datetime,
                    'quota' => $request->quota,
                    'status' => $request->status ?? $event->status,
                ]);

                if ($this->isMusicCategory((int)$request->category_id)) {
                    if ($request->has('presales') || $request->boolean('sync_presales')) {$event->presales()->delete();
                        foreach ($request->input('presales', []) as $tier) {$event->presales()->create([
                                'name' => $tier['name'],
                                'price' => (int) $tier['price'],
                                'starts_at' => $tier['starts_at'],
                                'ends_at' => $tier['ends_at'],
                                'quota' => !empty($tier['quota']) ? (int)$tier['quota'] : null,
                            ]);
                        }
                    }
                } else {
                    $event->presales()->delete();
                }
            });

            $removedImages = array_diff($oldImages,$keptImages);
            foreach ($removedImages as$path) {
                if ($path && Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            }

            return response()->json($event->fresh(['organizer', 'category', 'presales']));
        } catch (\Throwable $e) {
            foreach ($newImages as$path) {
                if ($path && Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            }
            throw $e;
        }
    }

    public function destroy(Request $request, string$id)
    {
        $event = $this->findEventByIdOrSlug($id);
        if (!$event) {
            return response()->json(['message' => 'Event not found'], 404);
        }

        $user =$request->user();
        if ((int) $user->role_id !== 1 && (int) $event->organizer_id !== (int)$user->user_id) {
            return response()->json([
                'message' => 'Akses ditolak. Anda hanya dapat menghapus acara milik Anda sendiri.',
            ], 403);
        }

        $imagesToDelete = is_array($event->images) ?$event->images : [];

        try {
            $event->delete();

            foreach ($imagesToDelete as$path) {
                if ($path && Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            }

            return response()->json(['message' => 'Event deleted successfully']);
        } catch (QueryException $e) {
            return response()->json([
                'message' => 'Acara tidak dapat dihapus karena sudah memiliki riwayat pendaftaran peserta.',
            ], 422);
        }
    }

    public static function expireOverdueRegistrations(?int $eventId = null): void
    {
        $updatePayload = [
            'status' => 'expired',
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('registrations', 'cancelled_at')) {
            $updatePayload['cancelled_at'] = now();
        }

        DB::table('registrations')
            ->when($eventId, fn ($q) => $q->where('event_id',$eventId))
            ->whereIn('status', ['pending', 'pending_payment'])
            ->where('created_at', '<=', now()->subHours(2))
            ->update($updatePayload);
    }

    private function validateStatusTransition(string $currentStatus, string $newStatus, int$soldTickets): void
    {
        if ($currentStatus ===$newStatus) {
            return;
        }

        $allowedTransitions = [
            'draft' => ['published'],
            'published' => $soldTickets === 0 ? ['draft', 'ongoing', 'cancelled'] : ['ongoing', 'cancelled'],
            'ongoing' => ['completed'],
            'completed' => [],
            'cancelled' => [],
        ];

        $allowed = $allowedTransitions[$currentStatus] ?? [];

        if (!in_array($newStatus,$allowed, true)) {
            if ($currentStatus === 'published' && $newStatus === 'draft' &&$soldTickets > 0) {
                throw ValidationException::withMessages([
                    'status' => ['Acara tidak dapat dikembalikan ke Draft karena sudah memiliki pendaftar.'],
                ]);
            }

            throw ValidationException::withMessages([
                'status' => ["Perubahan status dari '{$currentStatus}' ke '{$newStatus}' tidak diizinkan."],
            ]);
        }
    }

    public function reports(Request $request)
    {
        self::expireOverdueRegistrations();
        $user =$request->user();

        $query = Event::with(['category'])
            ->withCount($this->activeRegistrationsCountConstraint())
            ->withSum($this->activeRegistrationsCountConstraint(), 'quantity')
            ->withSum([
                'registrations as paid_tickets_sum' => function ($q) {$q->whereIn('status', ['approved', 'paid']);
                },
            ], 'quantity')
            ->whereIn('status', ['published', 'ongoing', 'completed', 'cancelled'])
            ->orderByDesc('event_datetime');

        if ((int) $user->role_id === 2) {
            $query->where('organizer_id',$user->user_id);
        }

        $hasTransactionsTable = Schema::hasTable('transactions');

        $events =$query->get()->map(function ($ev) use ($hasTransactionsTable) {
            if ($hasTransactionsTable) {$txRevenue = (int) DB::table('transactions')
                    ->join('registrations', 'transactions.registration_id', '=', 'registrations.registration_id')
                    ->where('registrations.event_id', $ev->event_id)
                    ->whereIn('registrations.status', ['approved', 'paid'])
                    ->sum('transactions.amount');

                $ev->total_revenue =$txRevenue > 0
                    ? $txRevenue
                    : (int) ($ev->paid_tickets_sum ?? 0) * (int) ($ev->price ?? 0);
            } else {
                $ev->total_revenue = (int) ($ev->paid_tickets_sum ?? 0) * (int) ($ev->price ?? 0);
            }

            return $ev;
        });

        return response()->json($events);
    }
}