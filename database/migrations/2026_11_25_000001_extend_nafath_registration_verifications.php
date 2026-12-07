<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class ExtendNafathRegistrationVerifications extends Migration
{
    public function up()
    {
        Schema::table('nafath_verification_requests', function (Blueprint $table) {
            $table->string('purpose')->nullable();
            $table->string('capability_hash', 64)->nullable();
            $table->string('active_identity_hash', 64)->nullable()->unique();
            $table->text('encrypted_national_id')->nullable();
            $table->string('provider_trans_id')->nullable()->unique();
            $table->string('random')->nullable();
            $table->string('provider_status')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
        });
    }
    public function down()
    {
        // Preserve verification history and security metadata deliberately.
    }
}
