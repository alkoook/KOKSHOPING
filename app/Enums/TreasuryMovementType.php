<?php

namespace App\Enums;

enum TreasuryMovementType: string
{
    case Deposit = 'deposit';
    case Withdrawal = 'withdrawal';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
    case ExchangeIn = 'exchange_in';
    case ExchangeOut = 'exchange_out';
    case PaymentReceipt = 'payment_receipt';
    case PaymentDisbursement = 'payment_disbursement';
    case Reversal = 'reversal';
}
