<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CronRun extends Model
{
    public $timestamps = false;

    protected $table = 'lsf_cron_runs';

    protected $guarded = ['id'];
}
