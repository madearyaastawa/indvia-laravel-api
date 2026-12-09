<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Registration extends Model
{
    protected $table = 'registrations';

    protected $primaryKey = 'registration_id';

    protected $fillable = [
        'event_id', 'user_id', 'quantity', 'status', 'verified_at', 'checked_in_at', 'cancelled_at'
    ];
    
    protected $casts = [
        'quantity' => 'integer',
        'verified_at' => 'datetime',
        'checked_in_at' => 'datetime',
        'cancelled_at' => 'datetime'
    ];

    public function event(){
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function user(){
        return $this->belongsTo(User::class, 'user_id');
    }

    public function ticket()
    {
        return $this->hasOne(Ticket::class, 'registration_id', 'registration_id');
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class, 'registration_id', 'registration_id');
    }

    public function transaction()
    {
        return $this->hasOne(Transaction::class, 'registration_id', 'registration_id');
    }
}