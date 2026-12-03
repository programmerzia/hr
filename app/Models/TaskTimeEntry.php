<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TaskTimeEntry extends Model
{
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'seconds' => 'integer'];
    }

    public function segment()
    {
        return $this->belongsTo(TimeSegment::class, 'time_segment_id');
    }

    public function task()
    {
        return $this->belongsTo(Task::class, 'task_id');
    }
}
