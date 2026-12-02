<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->boolean('is_active')->default(true);
            // WhatsApp Cloud API credentials
            $t->string('phone_number_id')->nullable();
            $t->string('waba_id')->nullable();
            $t->string('app_id')->nullable();
            $t->string('display_phone')->nullable();
            $t->text('access_token')->nullable();
            $t->text('app_secret')->nullable();
            $t->string('webhook_verify_token')->nullable();
            $t->string('api_version', 20)->nullable();
            // Per-client sending controls (null = use global Settings)
            $t->unsignedInteger('batch_size')->nullable();
            $t->unsignedInteger('send_delay_ms')->nullable();
            $t->unsignedInteger('batch_pause_minutes')->nullable();
            $t->unsignedInteger('daily_limit')->nullable();
            $t->time('send_window_start')->nullable();
            $t->time('send_window_end')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 20)->default('client');
            $t->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('audiences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->text('description')->nullable();
            $t->timestamps();
            $t->unique(['client_id', 'name']);
        });

        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->foreignId('audience_id')->constrained()->cascadeOnDelete();
            $t->string('name')->nullable();
            $t->string('phone', 20);
            $t->json('custom_fields')->nullable();
            $t->string('status', 20)->default('subscribed'); // subscribed | opted_out
            $t->timestamp('opted_out_at')->nullable();
            $t->string('source', 20)->default('manual'); // manual | csv
            $t->timestamps();
            $t->unique(['audience_id', 'phone']);
            $t->index(['client_id', 'phone']);
            $t->index(['audience_id', 'status']);
        });

        Schema::create('contact_imports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->foreignId('audience_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('file_path');
            $t->string('phone_column')->nullable();
            $t->string('name_column')->nullable();
            $t->string('default_country_code', 6)->nullable();
            $t->string('status', 20)->default('pending'); // pending | processing | completed | failed
            $t->unsignedBigInteger('byte_offset')->default(0);
            $t->json('headers')->nullable();
            $t->unsignedInteger('total_rows')->default(0);
            $t->unsignedInteger('imported_rows')->default(0);
            $t->unsignedInteger('invalid_rows')->default(0);
            $t->json('errors')->nullable();
            $t->text('message')->nullable();
            $t->timestamps();
            $t->index('status');
        });

        Schema::create('message_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('language', 12)->default('en');
            $t->string('category', 20)->default('MARKETING');
            $t->string('status', 20)->default('draft'); // draft | pending | approved | rejected | paused | ...
            $t->string('meta_template_id')->nullable();
            $t->string('header_type', 12)->default('none'); // none | text | image | video | document
            $t->string('header_text')->nullable();
            $t->string('header_example')->nullable();
            $t->string('header_media_url', 1000)->nullable();
            $t->text('body');
            $t->string('footer')->nullable();
            $t->json('buttons')->nullable();
            $t->json('body_examples')->nullable();
            $t->text('rejection_reason')->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->timestamps();
            $t->unique(['client_id', 'name', 'language']);
        });

        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->foreignId('audience_id')->constrained()->cascadeOnDelete();
            $t->foreignId('message_template_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->string('status', 20)->default('draft'); // draft | scheduled | running | paused | completed | cancelled
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('next_batch_at')->nullable();
            $t->unsignedInteger('batch_size')->nullable();
            $t->unsignedInteger('batch_pause_minutes')->nullable();
            $t->json('variable_map')->nullable();
            $t->string('header_media_url', 1000)->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
            $t->index('status');
        });

        Schema::create('campaign_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('client_id')->index();
            $t->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $t->string('phone', 20);
            $t->string('status', 20)->default('pending'); // pending | processing | sent | delivered | read | failed | skipped
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('available_at')->nullable();
            $t->string('wa_message_id')->nullable()->index();
            $t->string('error_code', 30)->nullable();
            $t->string('error_message', 500)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamp('failed_at')->nullable();
            $t->timestamps();
            $t->index(['campaign_id', 'status', 'available_at']);
            $t->index(['client_id', 'sent_at']);
        });

        Schema::create('inbound_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('client_id')->nullable()->index();
            $t->string('from_phone', 20)->index();
            $t->string('wa_message_id')->nullable()->unique();
            $t->string('type', 30)->nullable();
            $t->text('body')->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamps();
        });

        Schema::create('test_sends', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('message_template_id')->nullable()->constrained()->nullOnDelete();
            $t->string('phone', 20);
            $t->string('status', 20)->default('sent'); // sent | delivered | read | failed
            $t->string('wa_message_id')->nullable()->index();
            $t->text('error')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->text('value')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['settings', 'test_sends', 'inbound_messages', 'campaign_recipients', 'campaigns', 'message_templates', 'contact_imports', 'contacts', 'audiences'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('client_id');
            $t->dropColumn('role');
        });
        Schema::dropIfExists('clients');
    }
};
