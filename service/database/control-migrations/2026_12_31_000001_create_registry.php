<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'obi_control';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->create('obi_tenants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->boolean('active')->default(false);
        });
        $schema->create('obi_principals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('issuer');
            $t->foreignId('subject')->constrained('obi_pilot_users');
            $t->unique(['issuer', 'subject']);
            $t->boolean('active')->default(false);
            $t->foreignUuid('selected_tenant')->nullable()->constrained('obi_tenants');
        });
        $schema->create('obi_memberships', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('principal_id')->constrained('obi_principals');
            $t->foreignUuid('tenant_id')->constrained('obi_tenants');
            $t->unique(['principal_id', 'tenant_id']);
            $t->string('role');
            $t->boolean('active')->default(false);
        });
        $schema->create('obi_sources', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('obi_tenants');
            $t->string('code');
            $t->unique(['tenant_id', 'code']);
            $t->string('driver');
            $t->string('dialect');
            $t->string('endpoint_ref');
            $t->string('credential_ref');
            $t->json('policy');
            $t->boolean('active')->default(false);
        });
    }

    public function down(): void
    {
        foreach (['obi_sources', 'obi_memberships', 'obi_principals', 'obi_tenants'] as $table) {
            Schema::connection($this->connection)->dropIfExists($table);
        }
    }
};
