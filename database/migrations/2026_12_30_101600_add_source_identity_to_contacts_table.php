<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table)
        {
            if (! Schema::hasColumn('contacts', 'source_provider'))
            {
                $table->string('source_provider', 40)->nullable()->after('source_id');
            }

            if (! Schema::hasColumn('contacts', 'source_reference_id'))
            {
                $table->string('source_reference_id')->nullable()->after('source_provider');
            }
        });

        Schema::table('contacts', function (Blueprint $table)
        {
            $table->unique(
                ['team_id', 'source_provider', 'source_reference_id'],
                'contacts_team_source_reference_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table)
        {
            $table->dropUnique('contacts_team_source_reference_unique');

            if (Schema::hasColumn('contacts', 'source_reference_id'))
            {
                $table->dropColumn('source_reference_id');
            }

            if (Schema::hasColumn('contacts', 'source_provider'))
            {
                $table->dropColumn('source_provider');
            }
        });
    }
};
