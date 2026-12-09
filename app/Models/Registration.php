protected $primaryKey = 'registration_id';

protected $fillable = [
    'event_id',
    'user_id',
    'presale_id',
    'ticket_code',
    'quantity',
    'total_price',
    'payment_proof',
    'status',
    'verified_at',
    'checked_in_at',
    'cancelled_at',
];

protected $casts = [
    'verified_at' => 'datetime',
    'checked_in_at' => 'datetime',
    'cancelled_at' => 'datetime',
];