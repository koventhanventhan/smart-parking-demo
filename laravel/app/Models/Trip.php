<?php
// Production Laravel model (sample)
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Trip extends Model
{
    protected $fillable = [
        'plate', 'location_id', 'entry_at', 'exit_at',
        'status', 'anpr_confidence', 'fee',
    ];

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    /** Same rules as src/FeeCalculator.php: grace, hourly round-up, daily cap. */
    public function feeDue(): float
    {
        $minutes = $this->entry_at->diffInMinutes(now());
        $grace = $this->location->grace_minutes;
        if ($minutes <= $grace) return 0.0;
        $hours = (int) ceil(($minutes - $grace) / 60);
        return min($hours * (float) $this->location->hourly_rate, (float) $this->location->daily_cap);
    }
}
