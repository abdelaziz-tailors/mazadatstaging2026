<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddNafathCallbackEvidence extends Migration
{
    public function up()
    {
        Schema::table('nafath_verification_requests', function (Blueprint $table) {
            $table->string('account_type')->nullable();
            $table->string('identity_claim')->nullable();
            $table->string('callback_digest', 64)->nullable()->unique();
            $table->timestamp('callback_verified_at')->nullable();
        });
    }

    public function down() { /* Preserve verified evidence. */ }
}
