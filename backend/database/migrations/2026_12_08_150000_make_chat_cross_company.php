<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('chat_conversations', 'chat_conv_tenant_direct_unique')) {
            Schema::table('chat_conversations', function (Blueprint $table) {
                $table->dropUnique('chat_conv_tenant_direct_unique');
            });
        }

        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id')->nullable()->change();
        });

        if (! Schema::hasIndex('chat_conversations', 'chat_conv_direct_key_unique')) {
            Schema::table('chat_conversations', function (Blueprint $table) {
                $table->unique('direct_key', 'chat_conv_direct_key_unique');
            });
        }

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id')->nullable()->change();
        });

        Schema::table('chat_attachments', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('chat_conversations', 'chat_conv_direct_key_unique')) {
            Schema::table('chat_conversations', function (Blueprint $table) {
                $table->dropUnique('chat_conv_direct_key_unique');
            });
        }

        if (! Schema::hasIndex('chat_conversations', 'chat_conv_tenant_direct_unique')) {
            Schema::table('chat_conversations', function (Blueprint $table) {
                $table->unique(['tenant_id', 'direct_key'], 'chat_conv_tenant_direct_unique');
            });
        }
    }
};
