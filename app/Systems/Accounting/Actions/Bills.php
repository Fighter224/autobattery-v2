<?php

namespace App\Systems\Accounting\Actions;

use App\Database\Triggers;
use App\Support\Alerts;
use App\Support\Locked;
use App\Support\Proofs;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Accounting\Models\SupplierPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Bills
{
    /** A bill is paid in full, never in parts. $proofPath: an optional picture of the transfer slip or cheque, already saved with Proofs::store. */
    public static function pay(SupplierBill $bill, float $amount, string $method, ?string $reference, string $paidAt, ?int $userId, ?string $proofPath = null): SupplierPayment
    {
        $amount = round($amount, 2);

        return DB::connection('accounting')->transaction(function () use ($bill, $amount, $method, $reference, $paidAt, $userId, $proofPath) {
            Locked::fresh($bill); // someone else may have just paid it
            if (! in_array($bill->status, ['unpaid', 'partial'], true)) {
                throw ValidationException::withMessages(['status' => 'This bill is already '.strtolower(SupplierBill::STATUSES[$bill->status]).'.']);
            }
            if ($amount <= 0 || $amount !== $bill->outstanding()) {
                throw ValidationException::withMessages(['amount' => 'Supplier bills are paid in full: RM '.number_format($bill->outstanding(), 2).'.']);
            }
            $payment = $bill->payments()->create(['amount' => $amount, 'method' => $method, 'reference_no' => $reference, 'paid_at' => $paidAt, 'recorded_by' => $userId,
                'proof_path' => $proofPath]);
            if ($proofPath !== null) {
                Proofs::shareWithHq('accounting', $proofPath);
            }
            Locked::fresh($bill); // the trigger supplier_payments_update_bill has added the payment and marked the bill paid
            Triggers::expect($bill->status === 'paid', 'Accounting');

            return $payment;
        });
    }

    public static function void(SupplierBill $bill): void
    {
        DB::connection('accounting')->transaction(function () use ($bill) {
            Locked::fresh($bill);
            if ($bill->status !== 'unpaid') {
                throw ValidationException::withMessages(['status' => 'Only an unpaid bill can be voided.']);
            }
            $bill->update(['status' => 'void']);
        });
    }

    /** A new expense, waiting for a manager. $proofPath: an optional receipt picture, already saved with Proofs::store. */
    public static function submitExpense(array $data, ?int $userId, ?string $proofPath): OperatingExpense
    {
        return DB::connection('accounting')->transaction(function () use ($data, $userId, $proofPath) {
            $expense = OperatingExpense::create(['status' => 'submitted', 'submitted_by' => $userId, 'proof_path' => $proofPath] + $data);
            Alerts::expenseSubmitted($expense, $userId); // to the managers' bell
            if ($proofPath !== null) {
                Proofs::shareWithHq('accounting', $proofPath);
            }

            return $expense;
        });
    }

    /** Changes an expense still waiting for approval. A new receipt picture replaces the old one; none keeps it. */
    public static function updateExpense(OperatingExpense $e, array $data, ?string $proofPath): OperatingExpense
    {
        self::expectSubmitted($e);

        return DB::connection('accounting')->transaction(function () use ($e, $data, $proofPath) {
            $e->update($data + ($proofPath !== null ? ['proof_path' => $proofPath] : []));
            if ($proofPath !== null) {
                Proofs::shareWithHq('accounting', $proofPath);
            }

            return $e;
        });
    }

    public static function approveExpense(OperatingExpense $e, int $userId): void
    {
        self::expectSubmitted($e);
        $e->update(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(), 'rejection_reason' => null]);
    }

    public static function rejectExpense(OperatingExpense $e, int $userId, string $reason): void
    {
        self::expectSubmitted($e);
        $e->update(['status' => 'rejected', 'approved_by' => $userId, 'approved_at' => now(), 'rejection_reason' => $reason]);
    }

    private static function expectSubmitted(OperatingExpense $e): void
    {
        if ($e->status !== 'submitted') {
            throw ValidationException::withMessages(['status' => 'This expense was already '.$e->status.'.']);
        }
    }
}
