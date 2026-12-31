<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'obi_control';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->getSchemaBuilder()->create('obi_contexts', function (Blueprint $t) {
            $t->uuid('version')->primary();
            $t->foreignUuid('source_id')->constrained('obi_sources');
            $t->string('binding', 64);
            $t->text('document');
            $t->string('state')->default('draft');
            $t->integer('created_at');
            $t->integer('approved_at')->nullable();
            $t->integer('activated_at')->nullable();
            $t->integer('expires_at')->nullable();
            $t->integer('ended_at')->nullable();
            $t->index(['source_id', 'state']);
        });
        $db->statement("CREATE UNIQUE INDEX obi_current ON obi_contexts(source_id) WHERE state='active'");
        $db->statement("CREATE TRIGGER obi_immutable BEFORE UPDATE OF version,source_id,binding,document,created_at ON obi_contexts
            BEGIN SELECT RAISE(ABORT,'Immutable snapshot'); END");
    }

    public function down(): void
    {
        DB::connection($this->connection)->getSchemaBuilder()->dropIfExists('obi_contexts');
    }
};
