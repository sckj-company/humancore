<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        $this->deduplicateDirectConversations();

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

    private function deduplicateDirectConversations(): void
    {
        $duplicateKeys = DB::table('chat_conversations')
            ->select('direct_key')
            ->whereNotNull('direct_key')
            ->groupBy('direct_key')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('direct_key');

        foreach ($duplicateKeys as $key) {
            $conversations = DB::table('chat_conversations')
                ->where('direct_key', $key)
                ->orderBy('id')
                ->get();

            if ($conversations->count() < 2) {
                continue;
            }

            $primary = $conversations->first();
            $primaryId = (int) $primary->id;
            $latestMessageAt = $primary->last_message_at;

            foreach ($conversations->slice(1) as $duplicate) {
                $dupId = (int) $duplicate->id;

                if ($duplicate->last_message_at && (! $latestMessageAt || $duplicate->last_message_at > $latestMessageAt)) {
                    $latestMessageAt = $duplicate->last_message_at;
                }

                // Move messages to primary conversation
                DB::table('chat_messages')
                    ->where('conversation_id', $dupId)
                    ->update(['conversation_id' => $primaryId]);

                // Merge participants preserving highest read receipt
                $dupParticipants = DB::table('chat_participants')
                    ->where('conversation_id', $dupId)
                    ->get();

                foreach ($dupParticipants as $dupPart) {
                    $existingPart = DB::table('chat_participants')
                        ->where('conversation_id', $primaryId)
                        ->where('user_id', $dupPart->user_id)
                        ->first();

                    if ($existingPart) {
                        $bestReadMsgId = max(
                            (int) ($existingPart->last_read_message_id ?? 0),
                            (int) ($dupPart->last_read_message_id ?? 0)
                        );
                        $bestReadAt = $existingPart->last_read_at;
                        if ($dupPart->last_read_at && (! $bestReadAt || $dupPart->last_read_at > $bestReadAt)) {
                            $bestReadAt = $dupPart->last_read_at;
                        }

                        DB::table('chat_participants')
                            ->where('id', $existingPart->id)
                            ->update([
                                'last_read_message_id' => $bestReadMsgId > 0 ? $bestReadMsgId : null,
                                'last_read_at' => $bestReadAt,
                            ]);

                        DB::table('chat_participants')->where('id', $dupPart->id)->delete();
                    } else {
                        DB::table('chat_participants')
                            ->where('id', $dupPart->id)
                            ->update(['conversation_id' => $primaryId]);
                    }
                }

                DB::table('chat_conversations')->where('id', $dupId)->delete();
            }

            if ($latestMessageAt !== $primary->last_message_at) {
                DB::table('chat_conversations')
                    ->where('id', $primaryId)
                    ->update(['last_message_at' => $latestMessageAt]);
            }
        }
    }
};
