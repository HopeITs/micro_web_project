<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * X13 (owner, 23 December 2026): «القصة بالإنكليزي» and «النشر على الموقع» are no longer ticked by hand; they are done when the website
 * dashboard says so (FollowPath::proofs). Data only, in the approved table `follow_steps` (v1.14); decisions already stored stay.
 */
return new class extends Migration
{
    private const PROOFS = ['القصة بالإنكليزي' => 'website_english', 'النشر على الموقع' => 'website_published'];

    public function up(): void
    {
        foreach (self::PROOFS as $name => $proof) {
            DB::table('follow_steps')->where('name_ar', $name)->where('proof', 'manual')->update(['proof' => $proof, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::PROOFS as $name => $proof) {
            DB::table('follow_steps')->where('name_ar', $name)->where('proof', $proof)->update(['proof' => 'manual', 'updated_at' => now()]);
        }
    }
};
