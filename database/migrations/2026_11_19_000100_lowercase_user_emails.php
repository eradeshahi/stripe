<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Lowercase stored emails; an address whose lowercase form is already taken is left for an operator. */
    public function up(): void
    {
        foreach (DB::table('users')->select('id', 'email')->orderBy('id')->get() as $user) {
            $lower = mb_strtolower(trim($user->email));

            if ($lower === $user->email || DB::table('users')->where('id', '!=', $user->id)->whereRaw('lower(email) = ?', [$lower])->exists()) {
                continue;
            }

            DB::table('users')->where('id', $user->id)->update(['email' => $lower]);
        }
    }

    public function down(): void {}
};
