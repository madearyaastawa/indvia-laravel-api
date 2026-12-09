<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RegistrationController extends Controller
{
    private const ACTIVE_STATUSES = ['pending', 'pending_payment', 'approved', 'paid'];
    private const PAID_STATUSES = ['approved', 'paid'];
    private const MAX_TICKETS_PER_USER = 5;

    /**
     * Ubah otomatis pendaftaran pending > 2 jam menjadi expired agar kuota kembali terbuka.
     */
    private function expireOverdueRegistrations(?int $eventId = null): void
    {
        DB::table('registrations')
            ->when($eventId, fn ($q) => $q->where('event_id', $eventId))
            ->whereIn('status', ['pending', 'pending_payment'])
            ->where('created_at', '<=', now()->subHours(2))
            ->update([
                'status' => 'expired',
                'cancelled_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Hitung harga tiket satuan saat ini (mendukung sesi presale aktif pada kategori Musik).
     */
    private function resolveCurrentTicketPrice(Event $event, int $qtyRequested): array
    {
        $now = Carbon::now();
        $activeTier = $event->presales()
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>=', $now)
            ->orderBy('starts_at')
            ->first();

        if ($activeTier) {
            if ($activeTier->quota !== null) {
                $tierSold = (int) DB::table('registrations')
                    ->where('event_id', $event->event_id)
                    ->where('presale_id', $activeTier->presale_id ?? $activeTier->id)
                    ->whereIn('status', self::ACTIVE_STATUSES)
                    ->sum('quantity');

                if (($tierSold + $qtyRequested) > (int) $activeTier->quota) {
                    return [
                        'unit_price' => (int) $event->price,
                        'presale_id' => null,
                        'tier_name' => 'Reguler / OTS',
                    ];
                }
            }

            return [
                'unit_price' => (int) $activeTier->price,
                'presale_id' => $activeTier->presale_id ?? $activeTier->id,
                'tier_name' => $activeTier->name,
            ];
        }

        return [
            'unit_price' => (int) $event->price,
            'presale_id' => null,
            'tier_name' => 'Reguler',
        ];
    }

    /**
     * Daftar tiket / riwayat pendaftaran milik user yang sedang login.
     */
    public function myTickets(Request $request)
    {
        $this->expireOverdueRegistrations();
        $user = $request->user();

        $registrations = Registration::with(['event.category', 'event.organizer'])
            ->where('user_id', $user->user_id)
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($reg) {
                $reg->expires_at = in_array($reg->status, ['pending', 'pending_payment'], true)
                    ? Carbon::parse($reg->created_at)->addHours(2)->toIso8601String()
                    : null;
                return $reg;
            });

        return response()->json($registrations);
    }

    /**
     * Daftar pendaftar & ringkasan tiket per acara untuk Organizer / Admin.
     */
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

        $this->expireOverdueRegistrations($event->event_id);

        $participants = Registration::with(['user:user_id,name,email'])
            ->where('event_id', $event->event_id)
            ->orderByDesc('created_at')
            ->get();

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

    /**
     * Pendaftaran / pembelian multi-tiket (maksimal 5 tiket aktif per akun per acara).
     */
    public function store(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,event_id',
            'quantity' => 'required|integer|min:1|max:' . self::MAX_TICKETS_PER_USER,
            'payment_proof' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        $user = $request->user();
        $qtyRequested = (int) $request->quantity;
        $eventId = (int) $request->event_id;

        $this->expireOverdueRegistrations($eventId);

        $proofPath = null;
        if ($request->hasFile('payment_proof')) {
            $proofPath = $request->file('payment_proof')->store('payment-proofs', 'public');
        }

        try {
            $registration = DB::transaction(function () use ($eventId, $user, $qtyRequested, $proofPath) {
                $event = Event::with('presales')
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!in_array(strtolower($event->status), ['published', 'ongoing'], true)) {
                    abort(422, 'Pendaftaran untuk acara ini tidak tersedia.');
                }

                // 1. Cek batas maksimal 5 tiket aktif per akun pada acara yang sama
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

                // 3. Hitung harga satuan & total
                $pricing = $this->resolveCurrentTicketPrice($event, $qtyRequested);
                $totalPrice = $pricing['unit_price'] * $qtyRequested;
                $isFree = $totalPrice === 0;

                $status = $isFree
                    ? 'paid'
                    : ($proofPath ? 'pending' : 'pending_payment');

                return Registration::create([
                    'event_id' => $event->event_id,
                    'user_id' => $user->user_id,
                    'presale_id' => $pricing['presale_id'],
                    'ticket_code' => 'IND-' . strtoupper(Str::random(10)),
                    'quantity' => $qtyRequested,
                    'total_price' => $totalPrice,
                    'payment_proof' => $proofPath,
                    'status' => $status,
                    'verified_at' => $isFree ? now() : null,
                ]);
            });

            return response()->json([
                'message' => $registration->status === 'paid'
                    ? 'Pendaftaran berhasil! E-Ticket Anda sudah aktif.'
                    : 'Pendaftaran berhasil! Selesaikan pembayaran dalam 2 jam agar kuota tidak hangus.',
                'expires_at' => in_array($registration->status, ['pending', 'pending_payment'], true)
                    ? Carbon::parse($registration->created_at)->addHours(2)->toIso8601String()
                    : null,
                'data' => $registration->load(['event']),
            ], 201);
        } catch (\Throwable $e) {
            if ($proofPath && Storage::disk('public')->exists($proofPath)) {
                Storage::disk('public')->delete($proofPath);
            }

            if ($e->getCode() === 422 || method_exists($e, 'getStatusCode')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            throw $e;
        }
    }

    /**
     * Peserta mengunggah atau memperbarui bukti pembayaran (dalam batas 2 jam).
     */
    public function uploadPaymentProof(Request $request, int $id)
    {
        $request->validate([
            'payment_proof' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        $registration = Registration::where('registration_id', $id)->firstOrFail();
        $user = $request->user();

        if ((int) $registration->user_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $this->expireOverdueRegistrations($registration->event_id);
        $registration->refresh();

        if (!in_array($registration->status, ['pending', 'pending_payment'], true)) {
            return response()->json([
                'message' => "Bukti pembayaran tidak dapat diunggah karena status transaksi sudah '{$registration->status}'.",
            ], 422);
        }

        $oldProof = $registration->payment_proof;
        $newProof = $request->file('payment_proof')->store('payment-proofs', 'public');

        $registration->update([
            'payment_proof' => $newProof,
            'status' => 'pending',
        ]);

        if ($oldProof && Storage::disk('public')->exists($oldProof)) {
            Storage::disk('public')->delete($oldProof);
        }

        return response()->json([
            'message' => 'Bukti pembayaran berhasil diunggah dan menunggu verifikasi penyelenggara.',
            'data' => $registration->fresh('event'),
        ]);
    }

    /**
     * Organizer / Admin memverifikasi (approve / reject) pembayaran peserta.
     */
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

        $this->expireOverdueRegistrations($registration->event_id);
        $registration->refresh();

        if (!in_array($registration->status, ['pending', 'pending_payment'], true)) {
            return response()->json([
                'message' => "Transaksi tidak dapat diverifikasi karena berstatus '{$registration->status}'.",
            ], 422);
        }

        if ($request->action === 'approve') {
            $registration->update([
                'status' => 'paid',
                'verified_at' => now(),
            ]);

            return response()->json([
                'message' => 'Pembayaran disetujui. E-Ticket peserta telah aktif.',
                'data' => $registration->fresh(['user', 'event']),
            ]);
        }

        $registration->update([
            'status' => 'rejected',
            'cancelled_at' => now(),
        ]);

        return response()->json([
            'message' => 'Pembayaran ditolak dan kuota tiket telah dikembalikan.',
            'data' => $registration->fresh(['user', 'event']),
        ]);
    }

    /**
     * Peserta membatalkan pesanan yang masih belum dibayar (pending / pending_payment).
     */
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

        $registration->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        return response()->json([
            'message' => 'Pesanan berhasil dibatalkan dan kuota telah dilepaskan.',
            'data' => $registration->fresh('event'),
        ]);
    }

    /**
     * Pemindaian QR Code / Check-in oleh Checker / Organizer (khusus acara berstatus 'ongoing').
     */
    public function checkIn(Request $request)
    {
        $request->validate([
            'ticket_code' => 'required|string',
            'event_id' => 'nullable|integer',
        ]);

        $registration = Registration::with(['event', 'user'])
            ->where('ticket_code', trim($request->ticket_code))
            ->first();

        if (!$registration) {
            return response()->json(['message' => 'Kode tiket tidak ditemukan.'], 404);
        }

        if ($request->filled('event_id') && (int) $registration->event_id !== (int) $request->event_id) {
            return response()->json(['message' => 'Tiket ini bukan untuk acara yang sedang dipilih.'], 422);
        }

        $user = $request->user();
        if ((int) $user->role_id !== 1 && (int) $registration->event->organizer_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Anda tidak memiliki akses check-in untuk acara ini.'], 403);
        }

        // 1. Wajib status acara = ongoing
        if (strtolower($registration->event->status) !== 'ongoing') {
            return response()->json([
                'message' => "Check-in ditolak. Status acara saat ini adalah '{$registration->event->status}' (hanya diizinkan saat 'ongoing').",
            ], 422);
        }

        // 2. Wajib tiket berstatus lunas / disetujui
        if (!in_array($registration->status, self::PAID_STATUSES, true)) {
            return response()->json([
                'message' => "Tiket tidak valid untuk masuk (status: {$registration->status}).",
            ], 422);
        }

        // 3. Cegah pemakaian tiket ganda
        if ($registration->checked_in_at !== null) {
            return response()->json([
                'message' => 'Tiket sudah pernah digunakan check-in pada ' . Carbon::parse($registration->checked_in_at)->format('d M Y H:i') . '.',
            ], 422);
        }

        $registration->update([
            'checked_in_at' => now(),
        ]);

        return response()->json([
            'message' => "Check-in berhasil! ({$registration->quantity} tiket atas nama {$registration->user->name})",
            'data' => $registration->fresh(['event', 'user']),
        ]);
    }
}