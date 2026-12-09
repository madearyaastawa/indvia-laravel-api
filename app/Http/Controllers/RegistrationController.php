<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Registration;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class RegistrationController extends Controller
{
    private const ACTIVE_STATUSES = ['pending', 'pending_payment', 'approved', 'paid'];
    private const PAID_STATUSES = ['approved', 'paid'];
    private const MAX_TICKETS_PER_USER = 5;

    private function registrationRelations(): array
    {
        $relations = ['event.category', 'event.organizer', 'user'];
        if (method_exists(Registration::class, 'tickets')) {
            $relations[] = 'tickets';
        }
        if (method_exists(Registration::class, 'ticket')) {
            $relations[] = 'ticket';
        }
        if (method_exists(Registration::class, 'transaction')) {
            $relations[] = 'transaction';
        }
        return $relations;
    }

    private function enrichRegistration(Registration $reg): Registration
    {
        $unitPrice = (int) ($reg->event->price ?? 0);
        $txAmount = isset($reg->transaction) ? (int) ($reg->transaction->amount ?? 0) : 0;

        $reg->total_price = $txAmount > 0 ? $txAmount : ((int) $reg->quantity * $unitPrice);
        $reg->ticket_code = $reg->tickets?->first()?->ticket_code
            ?? $reg->ticket?->ticket_code
            ?? ('REG-' . $reg->registration_id);
        $reg->expires_at = in_array($reg->status, ['pending', 'pending_payment'], true)
            ? Carbon::parse($reg->created_at)->addHours(2)->toIso8601String()
            : null;

        return $reg;
    }

    public function index(Request $request)
    {
        EventController::expireOverdueRegistrations();
        $user = $request->user();

        $query = Registration::with($this->registrationRelations())
            ->orderByDesc('created_at');

        if ((int) $user->role_id === 3) {
            $query->where('user_id', $user->user_id);
        } elseif ((int) $user->role_id === 2) {
            $query->whereHas('event', fn ($q) => $q->where('organizer_id', $user->user_id));
        }

        $items = $query->get()->map(fn ($reg) => $this->enrichRegistration($reg));
        return response()->json($items);
    }

    public function show(Request $request, string $id)
    {
        EventController::expireOverdueRegistrations();
        $reg = Registration::with($this->registrationRelations())
            ->where('registration_id', (int) $id)
            ->firstOrFail();

        $user = $request->user();
        if ((int) $user->role_id === 3 && (int) $reg->user_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        if ((int) $user->role_id === 2 && (int) $reg->event?->organizer_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        return response()->json($this->enrichRegistration($reg));
    }

    public function myTickets(Request $request)
    {
        EventController::expireOverdueRegistrations();
        $user = $request->user();

        $registrations = Registration::with($this->registrationRelations())
            ->where('user_id', $user->user_id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($reg) => $this->enrichRegistration($reg));

        return response()->json($registrations);
    }

    public function eventParticipants(Request $request, string $eventId)
    {
        $event = ctype_digit($eventId)
            ? Event::where('event_id', (int) $eventId)->first()
            : Event::where('slug', $eventId)->first();

        if (!$event) {
            return response()->json(['message' => 'Acara tidak ditemukan.'], 404);
        }

        $user = $request->user();
        if ((int) $user->role_id !== 1 && (int) $event->organizer_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        EventController::expireOverdueRegistrations($event->event_id);

        $relations = ['user:user_id,name,email'];
        if (method_exists(Registration::class, 'tickets')) {
            $relations[] = 'tickets.attendance';
        }
        if (method_exists(Registration::class, 'transaction')) {
            $relations[] = 'transaction';
        }

        $participants = Registration::with($relations)
            ->where('event_id', $event->event_id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($reg) => $this->enrichRegistration($reg));

        $activeRegs = $participants->whereIn('status', self::ACTIVE_STATUSES);
        $paidRegs = $participants->whereIn('status', self::PAID_STATUSES);

        return response()->json([
            'event' => $event,
            'summary' => [
                'total_transactions' => $activeRegs->count(),
                'total_tickets_booked' => (int) $activeRegs->sum('quantity'),
                'total_tickets_paid' => (int) $paidRegs->sum('quantity'),
                'total_checked_in_tickets' => (int) $paidRegs->whereNotNull('checked_in_at')->sum('quantity'),
                'total_revenue' => (int) $paidRegs->sum('total_price'),
                'remaining_quota' => max(0, (int) $event->quota - (int) $activeRegs->sum('quantity')),
            ],
            'participants' => $participants->values(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,event_id',
            'quantity' => 'nullable|integer|min:1|max:' . self::MAX_TICKETS_PER_USER,
        ]);

        $user = $request->user();
        $qtyRequested = max(1, (int) $request->input('quantity', 1));
        $eventId = (int) $request->event_id;

        EventController::expireOverdueRegistrations($eventId);

        try {
            $payload = DB::transaction(function () use ($eventId, $user, $qtyRequested) {
                $event = Event::with('presales')
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!in_array(strtolower((string) $event->status), ['published', 'ongoing'], true)) {
                    abort(422, 'Pendaftaran untuk acara ini tidak tersedia.');
                }

                // 1. Batas maksimal 5 tiket aktif per akun pada acara yang sama
                $userActiveTickets = (int) DB::table('registrations')
                    ->where('event_id', $event->event_id)
                    ->where('user_id', $user->user_id)
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->sum('quantity');

                if (($userActiveTickets + $qtyRequested) > self::MAX_TICKETS_PER_USER) {
                    $remainingAllowed = max(0, self::MAX_TICKETS_PER_USER - $userActiveTickets);
                    abort(
                        422,
                        "Batas maksimal adalah 5 tiket per akun. Sisa kuota pembelian Anda untuk acara ini: {$remainingAllowed} tiket."
                    );
                }

                // 2. Cek sisa kuota keseluruhan berdasarkan SUM(quantity)
                $totalBooked = (int) DB::table('registrations')
                    ->where('event_id', $event->event_id)
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->sum('quantity');

                if (($totalBooked + $qtyRequested) > (int) $event->quota) {
                    $available = max(0, (int) $event->quota - $totalBooked);
                    abort(422, "Kuota tidak mencukupi. Tersisa {$available} tiket.");
                }

                // 3. Tentukan harga aktif (Presale Musik atau Reguler)
                $now = Carbon::now();
                $activePresale = $event->presales()
                    ->where('starts_at', '<=', $now)
                    ->where('ends_at', '>=', $now)
                    ->orderBy('starts_at')
                    ->first();

                $unitPrice = $activePresale ? (int) $activePresale->price : (int) $event->price;
                $presaleName = $activePresale?->name;
                $totalAmount = $unitPrice * $qtyRequested;
                $isFree = $totalAmount === 0;

                $regData = [
                    'event_id' => $event->event_id,
                    'user_id' => $user->user_id,
                    'quantity' => $qtyRequested,
                    'status' => $isFree ? 'paid' : 'pending_payment',
                ];

                if ($isFree && Schema::hasColumn('registrations', 'verified_at')) {
                    $regData['verified_at'] = now();
                }

                $registration = Registration::create($regData);

                // Jika acara gratis, langsung terbitkan tiket QR
                if ($isFree) {
                    $tickets = PaymentController::issueTickets($registration);
                    return [
                        'registration' => $registration->fresh($this->registrationRelations()),
                        'tickets' => $tickets,
                        'transaction' => null,
                        'snap_token' => null,
                    ];
                }

                // Jika acara berbayar, buat transaksi Midtrans & minta Snap Token
                $orderId = sprintf(
                    'INDVIA-%d-%d-%s',
                    $event->event_id,
                    $registration->registration_id,
                    strtoupper(Str::random(6))
                );

                $transaction = Transaction::create([
                    'registration_id' => $registration->registration_id,
                    'order_id' => $orderId,
                    'amount' => $totalAmount,
                    'presale_name' => $presaleName,
                    'payment_status' => 'pending',
                ]);

                $snapToken = PaymentController::requestSnapToken($transaction, $registration);

                return [
                    'registration' => $registration->fresh($this->registrationRelations()),
                    'tickets' => [],
                    'transaction' => $transaction,
                    'snap_token' => $snapToken,
                ];
            });

            $reg = $this->enrichRegistration($payload['registration']);

            return response()->json([
                'message' => $reg->status === 'paid'
                    ? 'Pendaftaran berhasil! E-Ticket QR Anda sudah aktif.'
                    : 'Pesanan berhasil dibuat! Selesaikan pembayaran dalam 2 jam agar kuota tidak hangus.',
                'snap_token' => $payload['snap_token'],
                'order_id' => $payload['transaction']?->order_id,
                'transaction' => $payload['transaction'],
                'tickets' => $payload['tickets'],
                'expires_at' => $reg->expires_at,
                'data' => $reg,
                'registration' => $reg,
            ], 201);
        } catch (\Throwable $e) {
            if ($e->getCode() === 422 || method_exists($e, 'getStatusCode')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return response()->json([
                'message' => $e->getMessage() ?: 'Gagal memproses pendaftaran.',
            ], 422);
        }
    }

    public function update(Request $request, string $id)
    {
        $registration = Registration::with('event')->where('registration_id', (int) $id)->firstOrFail();
        $user = $request->user();

        if ((int) $user->role_id === 3 && (int) $registration->user_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,pending_payment,approved,paid,cancelled,rejected,expired',
        ]);

        $newStatus = $validated['status'];
        $updateData = ['status' => $newStatus];

        if (in_array($newStatus, self::PAID_STATUSES, true) && Schema::hasColumn('registrations', 'verified_at')) {
            $updateData['verified_at'] = $registration->verified_at ?? now();
        }
        if (in_array($newStatus, ['cancelled', 'rejected', 'expired'], true) && Schema::hasColumn('registrations', 'cancelled_at')) {
            $updateData['cancelled_at'] = $registration->cancelled_at ?? now();
        }

        $registration->update($updateData);

        if (in_array($newStatus, self::PAID_STATUSES, true)) {
            PaymentController::issueTickets($registration);
        }

        return response()->json($this->enrichRegistration($registration->fresh($this->registrationRelations())));
    }

    public function verifyPayment(Request $request, int $id)
    {
        $request->validate([
            'action' => 'required|in:approve,reject',
        ]);

        $registration = Registration::with('event')->where('registration_id', $id)->firstOrFail();
        $user = $request->user();

        if ((int) $user->role_id !== 1 && (int) $registration->event->organizer_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        EventController::expireOverdueRegistrations($registration->event_id);
        $registration->refresh();

        if (!in_array($registration->status, ['pending', 'pending_payment'], true)) {
            return response()->json([
                'message' => "Transaksi tidak dapat diverifikasi karena berstatus '{$registration->status}'.",
            ], 422);
        }

        if ($request->action === 'approve') {
            $updateData = ['status' => 'paid'];
            if (Schema::hasColumn('registrations', 'verified_at')) {
                $updateData['verified_at'] = now();
            }
            $registration->update($updateData);
            PaymentController::issueTickets($registration);

            return response()->json([
                'message' => 'Pembayaran disetujui. E-Ticket QR peserta telah diterbitkan.',
                'data' => $this->enrichRegistration($registration->fresh($this->registrationRelations())),
            ]);
        }

        $updateData = ['status' => 'rejected'];
        if (Schema::hasColumn('registrations', 'cancelled_at')) {
            $updateData['cancelled_at'] = now();
        }
        $registration->update($updateData);

        return response()->json([
            'message' => 'Pembayaran ditolak dan kuota tiket telah dikembalikan.',
            'data' => $this->enrichRegistration($registration->fresh($this->registrationRelations())),
        ]);
    }

    public function cancel(Request $request, int $id)
    {
        $registration = Registration::where('registration_id', $id)->firstOrFail();
        $user = $request->user();

        if ((int) $registration->user_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        if (!in_array($registration->status, ['pending', 'pending_payment'], true)) {
            return response()->json([
                'message' => 'Pesanan yang sudah dibayar atau diproses tidak dapat dibatalkan.',
            ], 422);
        }

        $updateData = ['status' => 'cancelled'];
        if (Schema::hasColumn('registrations', 'cancelled_at')) {
            $updateData['cancelled_at'] = now();
        }
        $registration->update($updateData);

        return response()->json([
            'message' => 'Pesanan berhasil dibatalkan dan kuota telah dilepaskan.',
            'data' => $this->enrichRegistration($registration->fresh($this->registrationRelations())),
        ]);
    }

    public function destroy(Request $request, string $id)
    {
        $registration = Registration::with('event')->where('registration_id', (int) $id)->firstOrFail();
        $user = $request->user();

        if ((int) $user->role_id !== 1 && (int) $registration->event?->organizer_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $registration->delete();
        return response()->json(['message' => 'Data pendaftaran berhasil dihapus.']);
    }
}