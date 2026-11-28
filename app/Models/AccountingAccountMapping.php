<?php

namespace App\Models;

use App\Enums\FinancialAccountPurpose;
use Database\Factories\AccountingAccountMappingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAccountMapping extends Model
{
    /** @use HasFactory<AccountingAccountMappingFactory> */
    use HasFactory;

    protected $fillable = ['purpose', 'account_id', 'configured_by'];

    protected $table = 'accounting_account_mappings';

    protected function casts(): array
    {
        return ['purpose' => FinancialAccountPurpose::class];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function configuredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'configured_by');
    }
}
