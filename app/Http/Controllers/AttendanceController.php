<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AttendanceController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Attendance::with([
            'ticket.registration.event.presales',
            'ticket.registration.user',
        ]);

        if ((int) $user->role_id === 2) {
            $query->whereHas('ticket.registration.event', function ($q) use ($user) {
                $q->where('organizer_id', $user->user_id);
            });
        } elseif ((int) $user->role_id === 4) {
            $assignedEventIds = $user->checkedEvents()->pluck('events.event_id');
            $query->whereHas('ticket.registration', function ($q) use ($assignedEventIds) {
                $q->whereIn('event_id', $assignedEventIds);
            });
        }

        return response()->json($query->orderByDesc('checked_in_at')->get());
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $roleName = strtolower($user->role->role_name ?? '');

        if ($roleName !== 'checker' && (int) $user->role_id !== 4) {
            return response()->json([
                'message' => 'Akses ditolak. Hanya petugas Checker yang berwenang melakukan check-in peserta.',
            ], 403);
        }

        $request->validate([
            'ticket_code' => 'required|string',
            'event_id' => 'nullable|integer|exists:events,event_id',
        ]);

        $scannedCode = trim($request->ticket_code);

        $ticket = Ticket::with(['registration.event.presales', 'registration.user', 'attendance'])
            ->where(function ($q) use ($scannedCode) {
                $q->where('ticket_code', $scannedCode)
                    ->orWhere('qr_code', $scannedCode);
            })
            ->first();

        if (!$ticket) {
            return response()->json([
                'message' => 'Kode tiket tidak valid atau tidak ditemukan.',
            ], 404);
        }

        $registration = $ticket->registration;
        $event = $registration?->event;

        if (!$registration || !$event) {
            return response()->json([
                'message' => 'Data pendaftaran untuk tiket ini tidak valid.',
            ], 422);
        }

        // Validasi jika scanner sedang dikunci ke 1 event tertentu
        if ($request->filled('event_id') && (int) $event->event_id !== (int) $request->event_id) {
            return response()->json([
                'message' => "Tiket ini terdaftar untuk acara \"{$event->title}\", bukan untuk acara yang sedang dibuka.",
            ], 422);
        }

        // Assignment check khusus petugas Checker
        $isAssigned = Event::where('event_id', $event->event_id)
            ->whereHas('checkers', fn ($q) => $q->where('users.user_id', $user->user_id))
            ->exists();

        if (!$isAssigned) {
            return response()->json([
                'message' => 'Akses ditolak. Anda tidak ditugaskan sebagai checker untuk acara ini.',
            ], 403);
        }

        // Wajib status acara = ongoing (aturan state machine linear)
        if (strtolower((string) $event->status) !== 'ongoing') {
            return response()->json([
                'message' => "Check-in ditolak. Status acara saat ini adalah \"{$event->status}\" (hanya diizinkan saat acara berstatus \"ongoing\").",
            ], 422);
        }

        // Pastikan status pendaftaran sudah disetujui / lunas
        if (!in_array(strtolower((string) $registration->status), ['approved', 'paid'], true)) {
            return response()->json([
                'message' => 'Tiket belum aktif karena status pendaftaran belum lunas/disetujui.',
            ], 422);
        }

        // Cegah pemindaian tiket ganda
        if ($ticket->attendance) {
            return response()->json([
                'message' => "Tiket atas nama {$registration->user?->name} sudah pernah Check-in pada {$ticket->attendance->checked_in_at}.",
            ], 422);
        }

        $attendance = Attendance::create([
            'ticket_id' => $ticket->ticket_id,
            'checked_in_at' => now(),
        ]);

        // Sinkronkan timestamp audit trail ke tabel registrations
        if (Schema::hasColumn('registrations', 'checked_in_at') && !$registration->checked_in_at) {
            $registration->update(['checked_in_at' => now()]);
        }

        return response()->json([
            'message' => "Check-in berhasil! Selamat datang, {$registration->user?->name}.",
            'attendance' => $attendance->load(['ticket.registration.user', 'ticket.registration.event']),
        ], 201);
    }
}