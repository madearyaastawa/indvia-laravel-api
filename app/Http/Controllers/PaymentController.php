<?php

namespace App\Http\Controllers;

use App\Models\Registration;
use App\Models\Ticket;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public static function getSnapApiUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }

    public static function getCoreApiUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://api.midtrans.com/v2'
            : 'https://api.sandbox.midtrans.com/v2';
    }

    public static function issueTickets(Registration $registration)
    {
        $qty = max(1, (int) ($registration->quantity ?? 1));
        $existingCount = Ticket::where('registration_id', $registration->registration_id)->count();

        for ($i = $existingCount; $i < $qty; $i++) {
            $code = sprintf(
                'EVT-%d-%04d-%s',
                $registration->event_id,
                $registration->registration_id,
                strtoupper(Str::random(4))
            );

            Ticket::create([
                'registration_id' => $registration->registration_id,
                'ticket_code' => $code,
                'qr_code' => $code,
            ]);
        }

        return $registration->tickets()->get();
    }

    public static function issueTicket(Registration $registration): Ticket
    {
        return self::issueTickets($registration)->first();
    }

    public static function requestSnapToken(Transaction $transaction, Registration $registration): string
    {
        $serverKey = config('services.midtrans.server_key');
        if (empty($serverKey)) {
            throw new \RuntimeException('MIDTRANS_SERVER_KEY belum diatur di file .env backend.');
        }

        $event = $registration->event;
        $user = $registration->user;
        $qty = max(1, (int) ($registration->quantity ?? 1));
        $grossAmount = (int) $transaction->amount;
        $unitPrice = (int) floor($grossAmount / $qty);

        if ($unitPrice * $qty !== $grossAmount) {
            $qty = 1;
            $unitPrice = $grossAmount;
        }

        $itemName = $transaction->presale_name
            ? "{$event->title} ({$transaction->presale_name})"
            : $event->title;

        $payload = [
            'transaction_details' => [
                'order_id' => $transaction->order_id,
                'gross_amount' => $grossAmount,
            ],
            'item_details' => [
                [
                    'id' => 'EVT-' . $event->event_id,
                    'price' => $unitPrice,
                    'quantity' => $qty,
                    'name' => Str::limit($itemName, 50, ''),
                ],
            ],
            'customer_details' => [
                'first_name' => $user->name,
                'email' => $user->email,
            ],
        ];

        $response = Http::withOptions([
            'verify' => (bool) config('services.midtrans.is_production'),
        ])
            ->withBasicAuth($serverKey, '')
            ->acceptJson()
            ->post(self::getSnapApiUrl(), $payload);

        if (!$response->successful() || empty($response->json('token'))) {
            $errMsg = $response->json('error_messages.0')
                ?? $response->json('status_message')
                ?? 'Gagal mendapatkan Snap Token dari Midtrans.';
            throw new \RuntimeException($errMsg);
        }

        return $response->json('token');
    }

    private function applyMidtransStatus(
        Transaction $transaction,
        string $txStatus,
        ?string $fraudStatus = null,
        ?string $paymentType = null
    ): Transaction {
        $registration = $transaction->registration;
        $isSuccess = ($txStatus === 'settlement')
            || ($txStatus === 'capture' && ($fraudStatus === 'accept' || $fraudStatus === null));

        if ($isSuccess) {
            $transaction->update([
                'payment_status' => $txStatus,
                'payment_type' => $paymentType ?? $transaction->payment_type,
                'paid_at' => $transaction->paid_at ?? now(),
            ]);

            if ($registration) {
                $regUpdate = ['status' => 'paid'];
                if (Schema::hasColumn('registrations', 'verified_at')) {
                    $regUpdate['verified_at'] = $registration->verified_at ?? now();
                }
                $registration->update($regUpdate);
                self::issueTickets($registration);
            }
        } elseif ($txStatus === 'pending') {
            $transaction->update([
                'payment_status' => 'pending',
                'payment_type' => $paymentType ?? $transaction->payment_type,
            ]);
            if ($registration && $registration->status !== 'paid') {
                $registration->update(['status' => 'pending_payment']);
            }
        } elseif (in_array($txStatus, ['expire', 'cancel', 'deny'], true)) {
            $transaction->update([
                'payment_status' => $txStatus,
                'payment_type' => $paymentType ?? $transaction->payment_type,
            ]);
            if ($registration && $registration->status !== 'paid') {
                $regUpdate = [
                    'status' => $txStatus === 'expire' ? 'expired' : 'cancelled',
                ];
                if (Schema::hasColumn('registrations', 'cancelled_at')) {
                    $regUpdate['cancelled_at'] = $registration->cancelled_at ?? now();
                }
                $registration->update($regUpdate);
            }
        }

        return $transaction->fresh(['registration.ticket', 'registration.tickets', 'registration.event']);
    }

    public function midtransCallback(Request $request)
    {
        $serverKey = config('services.midtrans.server_key');
        $orderId = (string) $request->input('order_id');
        $statusCode = (string) $request->input('status_code');
        $grossAmount = (string) $request->input('gross_amount');
        $signatureKey = (string) $request->input('signature_key');

        $expectedSignature = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);

        if (!hash_equals($expectedSignature, $signatureKey)) {
            return response()->json(['message' => 'Invalid Midtrans signature.'], 403);
        }

        $transaction = Transaction::with('registration')
            ->where('order_id', $orderId)
            ->first();

        if (!$transaction) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        if ((int) round((float) $grossAmount) !== (int) $transaction->amount) {
            return response()->json(['message' => 'Nominal transaksi tidak sesuai.'], 422);
        }

        $this->applyMidtransStatus(
            $transaction,
            (string) $request->input('transaction_status'),
            $request->input('fraud_status'),
            $request->input('payment_type')
        );

        return response()->json(['message' => 'Callback Midtrans berhasil diproses.']);
    }

    public function syncStatus(Request $request, string $orderId)
    {
        $transaction = Transaction::with(['registration.event', 'registration.ticket', 'registration.tickets'])
            ->where('order_id', $orderId)
            ->first();

        if (!$transaction) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        $user = $request->user();
        $registration = $transaction->registration;

        if ((int) $user->role_id === 3 && (int) $registration->user_id !== (int) $user->user_id) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        if ($registration && $registration->status === 'paid') {
            $tickets = self::issueTickets($registration);
            return response()->json([
                'message' => 'Pembayaran sudah lunas! Tiket QR aktif.',
                'ticket' => $tickets->first(),
                'tickets' => $tickets,
                'transaction' => $transaction->fresh(['registration.ticket', 'registration.tickets']),
                'registration' => $registration->fresh(['event', 'ticket', 'tickets', 'transaction']),
            ]);
        }

        $serverKey = config('services.midtrans.server_key');
        $isProduction = (bool) config('services.midtrans.is_production');

        // Verifikasi langsung ke Midtrans Core API dengan retry 3x
        $txStatus = 'pending';
        $fraudStatus = null;
        $paymentType = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $response = Http::withOptions(['verify' => $isProduction])
                ->withBasicAuth($serverKey, '')
                ->acceptJson()
                ->get(self::getCoreApiUrl() . '/' . urlencode($orderId) . '/status');

            if ($response->successful()) {
                $txStatus = (string) $response->json('transaction_status', 'pending');
                $fraudStatus = $response->json('fraud_status');
                $paymentType = $response->json('payment_type');

                if (in_array($txStatus, ['settlement', 'capture', 'expire', 'cancel', 'deny'], true)) {
                    break;
                }
            }

            if ($attempt < 2) {
                sleep(1);
            }
        }

        $updated = $this->applyMidtransStatus($transaction, $txStatus, $fraudStatus, $paymentType);

        if ($updated->registration?->status !== 'paid') {
            return response()->json([
                'message' => "Status di Midtrans masih \"{$updated->payment_status}\". Pastikan simulasi pembayaran sudah diselesaikan.",
                'transaction' => $updated,
            ], 422);
        }

        return response()->json([
            'message' => 'Pembayaran terkonfirmasi lunas! Tiket QR Anda sudah terbit.',
            'ticket' => $updated->registration?->tickets?->first(),
            'tickets' => $updated->registration?->tickets ?? [],
            'transaction' => $updated,
            'registration' => $updated->registration,
        ]);
    }
}