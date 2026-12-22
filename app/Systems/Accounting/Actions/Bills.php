<?php

namespace App\Systems\Accounting\Actions;

use App\Support\Alerts;
use App\Support\Proofs;
use App\Systems\Accounting\Models\OperatingExpense;
use App\Systems\Accounting\Models\SupplierBill;
use App\Systems\Accounting\Models\SupplierPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Bills
{
    /** $proofPath: an optional picture of the transfer slip or cheque, already saved with Proofs::store. */
    public static function pay(SupplierBill $bill, float $amount, string $method, ?string $reference, string $paidAt, ?int $userId, ?string $proofPath = null): SupplierPayment
    {
        if (! in_array($bill->status, ['unpaid', 'partial'], true)) {
            throw ValidationException::withMessages(['status' => 'This bill is '.strtolower(SupplierBill::STATUSES[$bill->status]).'.']);
        }
        $amount = round($amount, 2);
        if ($amount <= 0 || $amount > $bill->outstanding()) {
            throw ValidationException::withMessages(['amount' => 'Amount must be more than 0 and at most '.number_format($bill->outstanding(), 2).'.']);
        }

        return DB::connection('accounting')->transaction(function () use ($bill, $amount, $method, $reference, $paidAt, $userId, $proofPath) {
            $payment = $bill->payments()->create(['amount' => $amount, 'method' => $method, 'reference_no' => $reference, 'paid_at' => $paidAt, 'recorded_by' => $userId,
                'proof_path' => $proofPath]);
            if ($proofPath !== null) {
                Proofs::shareWithHq('accounting', $proofPath);
            }
            $paid = round((float) $bill->paid_amount + $amount, 2);
            $bill->update(['paid_amount' => $paid, 'status' => $paid >= (float) $bill->amount ? 'paid' : 'partial']);

            return $payment;
        });
    }

    public static function void(SupplierBill $bill): void
    {
        if ($bill->status !== 'unpaid') {
            throw ValidationException::withMessages(['status' => 'Only an unpaid bill can be voided.']);
        }
        $bill->update(['status' => 'void']);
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
