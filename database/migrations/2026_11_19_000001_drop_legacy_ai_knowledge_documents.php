<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('ai_knowledge_documents');

        $permissions = config('permission.table_names.permissions', 'permissions');
        DB::table($permissions)
            ->where('guard_name', 'web')
            ->whereIn('name', ['ai-knowledge.view', 'ai-knowledge.reindex'])
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Dựng lại cấu trúc để có thể dùng mã cũ cùng bản sao lưu chỉ mục và quyền.
        Schema::create('ai_knowledge_documents', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('usage_guide_id')->nullable();
            $table->unsignedInteger('chunk_index')->default(0);
            $table->longText('content_text');
            $table->char('content_hash', 64);
            $table->char('vector_point_id', 36)->unique();
            $table->enum('status', ['pending', 'indexing', 'ready', 'failed'])->default('pending');
            $table->dateTime('indexed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['product_id', 'chunk_index'], 'akd_product_chunk_unique');
            $table->unique(['usage_guide_id', 'chunk_index'], 'akd_guide_chunk_unique');
            $table->index(['status', 'updated_at'], 'akd_status_updated_idx');
            $table->foreign('product_id', 'akd_product_fk')->references('id')->on('products')->restrictOnDelete();
            $table->foreign('usage_guide_id', 'akd_guide_fk')->references('id')->on('product_usage_guides')->restrictOnDelete();
        });

        $documents = DB::connection()->getQueryGrammar()->wrapTable('ai_knowledge_documents');
        DB::statement("ALTER TABLE {$documents}
            ADD CONSTRAINT `akd_exact_source_check` CHECK ((product_id IS NOT NULL AND usage_guide_id IS NULL) OR (product_id IS NULL AND usage_guide_id IS NOT NULL)),
            ADD CONSTRAINT `akd_content_not_blank` CHECK (CHAR_LENGTH(TRIM(content_text)) > 0),
            ADD CONSTRAINT `akd_ready_has_indexed_at` CHECK (status <> 'ready' OR indexed_at IS NOT NULL)");
    }
};