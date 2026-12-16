<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalLine extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = ['journal_entry_id', 'account_id', 'date', 'debit', 'credit', 'memo'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'debit' => 'float',
            'credit' => 'float',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
