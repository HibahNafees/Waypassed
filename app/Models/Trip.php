<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Trip extends Model
{
    protected $fillable = ['request', 'start_date', 'travelers', 'status', 'progress', 'plan', 'evidence', 'checks', 'routes', 'usage', 'error', 'checked_at'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'plan' => 'array',
            'evidence' => 'array',
            'checks' => 'array',
            'routes' => 'array',
            'usage' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Trip $t) => $t->public_id ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['done', 'failed'], true);
    }

    public function setProgress(string $status, ?string $progress = null): void
    {
        $this->forceFill(['status' => $status, 'progress' => $progress])->save();
    }
}
