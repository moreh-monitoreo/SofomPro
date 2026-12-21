<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalEntryLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['journal_entry_id', 'account', 'debit', 'credit', 'reference', 'concept'];

    protected $casts = ['debit' => 'float', 'credit' => 'float'];
}
