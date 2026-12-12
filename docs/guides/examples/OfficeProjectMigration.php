<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Vaulter\Database\VaulterDatabase;

return new class extends Migration
{
    public function up(): void
    {
        app(VaulterDatabase::class)->connection()->getSchemaBuilder()->create('office_project_materials', static function (Blueprint $table): void {
            $table->string('drive_id', 64);
            $table->string('purpose', 16);
            $table->string('node_id', 64)->nullable();
            $table->string('template_version', 64)->nullable();
            $table->primary(['drive_id', 'purpose']);
        });
    }

    public function down(): void
    {
        $connection = app(VaulterDatabase::class)->connection();
        if ($connection->table('office_project_materials')->exists()) {
            throw new LogicException('Disable automatic creation and retain the project bindings.');
        }

        $connection->getSchemaBuilder()->drop('office_project_materials');
    }
};
