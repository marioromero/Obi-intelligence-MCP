<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'obi_control';

    public function up(): void
    {
        Schema::connection($this->connection)->create('obi_business_audit', function (Blueprint $t) {
            $t->uuid('request_id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('principal_id');
            $t->uuid('source_id')->nullable();
            $t->string('operation');
            $t->integer('started_at');
            $t->string('status');
            $t->string('query_fingerprint', 64)->nullable();
            $t->integer('duration_ms')->nullable();
            $t->integer('rows')->nullable();
            $t->boolean('truncated')->nullable();
            $t->index(['principal_id', 'started_at']);
            $t->index(['source_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('obi_business_audit');
    }
};
