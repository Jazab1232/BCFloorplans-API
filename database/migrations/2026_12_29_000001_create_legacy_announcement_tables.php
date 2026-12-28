<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('legacy_announcement_campaigns')) {
            Schema::create('legacy_announcement_campaigns', function (Blueprint $table) {
                $table->id();
                $table->string('uuid', 36)->unique();
                $table->unsignedBigInteger('organization_id')->index();
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->string('audience', 20); // agents | vendors
                $table->string('status', 24)->default('draft'); // draft | running | paused | auto_paused | completed | cancelled
                $table->string('subject', 255);
                $table->longText('body_html');
                $table->string('from_name', 150)->nullable();
                $table->string('reply_to', 255)->nullable();
                $table->string('recipient_scope', 32)->default('migrated_only'); // migrated_only | all_active | selected
                $table->boolean('skip_previously_announced')->default(true);
                $table->json('settings_json')->nullable();
                $table->unsignedInteger('total_recipients')->default(0);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedSmallInteger('consecutive_failures')->default(0);
                $table->unsignedInteger('batches_completed')->default(0);
                $table->unsignedSmallInteger('last_batch_size')->default(0);
                $table->timestamp('last_batch_at')->nullable();
                $table->timestamp('next_batch_at')->nullable()->index();
                $table->text('pause_reason')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['organization_id', 'status', 'next_batch_at'], 'lac_org_status_next_idx');
            });
        }

        if (!Schema::hasTable('legacy_announcement_recipients')) {
            Schema::create('legacy_announcement_recipients', function (Blueprint $table) {
                $table->id();
                $table->foreignId('campaign_id')
                    ->constrained('legacy_announcement_campaigns')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('organization_id')->index();
                $table->string('recipient_type', 20); // agent | vendor
                $table->unsignedBigInteger('recipient_id');
                $table->string('email', 255);
                $table->string('name', 255)->nullable();
                $table->string('company_name', 255)->nullable();
                $table->boolean('requires_password_setup')->default(false);
                $table->string('status', 20)->default('pending'); // pending | sending | sent | failed | skipped
                $table->unsignedInteger('batch_number')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->unique(['campaign_id', 'email'], 'lar_campaign_email_unique');
                $table->index(['campaign_id', 'status'], 'lar_campaign_status_idx');
                $table->index(['organization_id', 'recipient_type', 'email', 'status'], 'lar_org_type_email_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_announcement_recipients');
        Schema::dropIfExists('legacy_announcement_campaigns');
    }
};
