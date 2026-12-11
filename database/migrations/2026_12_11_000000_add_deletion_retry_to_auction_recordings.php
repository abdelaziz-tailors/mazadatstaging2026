<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDeletionRetryToAuctionRecordings extends Migration
{
    public function up()
    {
        Schema::table('auction_recordings', function (Blueprint $table) {
            $table->timestamp('deletion_retry_at')->nullable();
            $table->unsignedInteger('deletion_failures')->default(0);
        });
    }

    public function down()
    {
        Schema::table('auction_recordings', function (Blueprint $table) {
            $table->dropColumn(['deletion_retry_at', 'deletion_failures']);
        });
    }
}
