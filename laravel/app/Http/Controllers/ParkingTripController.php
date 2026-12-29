<?php
// Production Laravel controller (sample — same business rules as public/index.php)
namespace App\Http\Controllers;

use App\Models\Trip;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ParkingTripController extends Controller
{
    /** ANPR entry: one active trip per plate, low confidence -> manual review. */
    public function entry(Request $request)
    {
        $data = $request->validate([
            'plate' => 'required|string|max:32',
            'location_id' => 'required|exists:locations,id',
            'confidence' => 'required|numeric|min:0|max:100',
        ]);

        return DB::transaction(function () use ($data) {
            $exists = Trip::where('plate', strtoupper($data['plate']))
                ->where('status', '!=', 'exited')
                ->lockForUpdate()
                ->exists();
            if ($exists) {
                return response()->json(['ok' => false, 'message' => 'Duplicate trip blocked.'], 409);
            }
            $trip = Trip::create([
                'plate' => strtoupper($data['plate']),
                'location_id' => $data['location_id'],
                'anpr_confidence' => $data['confidence'],
                'status' => $data['confidence'] < 80 ? 'review' : 'active',
                'entry_at' => now(),
            ]);
            return response()->json(['ok' => true, 'trip_id' => $trip->id]);
        });
    }

    /** Payment with idempotency key: a retried request never double-charges. */
    public function pay(Request $request, Trip $trip)
    {
        $data = $request->validate([
            'method' => 'required|in:card,wallet,cash',
            'idempotency_key' => 'required|string|max:64',
        ]);
        // payments.idempotency_key has a UNIQUE index (see database/schema.mysql.sql)
        $payment = $trip->payments()->firstOrCreate(
            ['idempotency_key' => $data['idempotency_key']],
            ['amount' => $trip->feeDue(), 'method' => $data['method'],
             'reference' => 'PAY-' . strtoupper(substr(md5($data['idempotency_key']), 0, 8))]
        );
        $trip->update(['status' => 'paid', 'fee' => $payment->amount]);
        return response()->json(['ok' => true, 'reference' => $payment->reference]);
    }

    /** Exit barrier opens only when paid or inside the grace period. */
    public function exit(Trip $trip)
    {
        if ($trip->status !== 'paid' && $trip->feeDue() > 0) {
            return response()->json(['ok' => false, 'message' => 'Payment pending.'], 402);
        }
        $trip->update(['status' => 'exited', 'exit_at' => now()]);
        return response()->json(['ok' => true, 'message' => 'Barrier opened.']);
    }
}
