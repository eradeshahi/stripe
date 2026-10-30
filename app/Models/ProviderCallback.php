<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/** Replay ledger for inbound provider callbacks. Deliberately outside the tenant scope. */
#[Unguarded]
class ProviderCallback extends Model {}
