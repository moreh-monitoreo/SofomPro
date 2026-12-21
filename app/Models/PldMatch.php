<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Posible coincidencia de un cliente con una lista; el oficial de cumplimiento la descarta o la confirma. */
class PldMatch extends Model
{
    public const STATUSES = [
        'pendiente' => 'Por revisar',
        'descartada' => 'Descartada (no es la misma persona)',
        'confirmada' => 'Confirmada',
    ];

    protected $fillable = ['customer_id', 'loan_id', 'watchlist_entry_id', 'source', 'listed_name', 'matched_on', 'score', 'status', 'resolution_note', 'resolved_by', 'resolved_at', 'subject', 'subject_name'];

    protected $casts = ['score' => 'float', 'resolved_at' => 'datetime'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function entry()
    {
        return $this->belongsTo(WatchlistEntry::class, 'watchlist_entry_id');
    }
}
