<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Źródło leadów dla automatu: branża + miasto wyszukiwane w Google. */
class LeadCampaign extends Model
{
    protected $fillable = ['source', 'pkd', 'months', 'industry', 'city', 'active', 'last_run_at', 'found', 'added', 'last_error'];

    protected $casts = ['active' => 'boolean', 'last_run_at' => 'datetime'];
}
