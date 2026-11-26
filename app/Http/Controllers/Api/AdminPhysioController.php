<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PhysioLedgerEntry;
use App\Models\User;
use App\Services\PhysioLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminPhysioController extends Controller
{
    public function __construct(
        protected PhysioLedgerService $ledgerService
    ) {}

    /**
     * Authorize and reverse a posted financial ledger transaction.
     */
    public function reverseTransaction(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        /** @var PhysioLedgerEntry $entry */
        $entry = PhysioLedgerEntry::findOrFail($id);

        $reversal = $this->ledgerService->reverseTransaction($entry, $validated['reason'], $user);

        return response()->json([
            'message' => "Transaction {$entry->reference_number} successfully reversed.",
            'reversal' => [
                'id' => $reversal->id,
                'reference_number' => $reversal->reference_number,
                'reversed_entry_id' => $reversal->reversed_entry_id,
                'amount' => (float) $reversal->amount,
                'reason' => $reversal->reversal_reason,
            ],
        ]);
    }
}
