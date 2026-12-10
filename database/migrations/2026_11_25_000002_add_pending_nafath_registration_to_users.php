<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPendingNafathRegistrationToUsers extends Migration
{
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            // Historical accounts retain their existing authentication behavior.
            $table->boolean('nafath_registration_pending')->default(false);
            $table->string('registration_reference', 36)->nullable()->unique();
            $table->string('registration_capability_hash', 64)->nullable();
            $table->timestamp('registration_expires_at')->nullable();
        });
    }

    public function down()
    {
        // Do not discard the pending-account authentication boundary or history.
    }
}
