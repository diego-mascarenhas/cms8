<?php

namespace Database\Seeders;

use App\Models\Module;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Get command instance, create dummy if null
     */
    private function getCommand()
    {
        if ($this->command === null)
        {
            return new class
            {
                public function info($message)
                {
                    echo "[INFO] $message\n";
                }

                public function warn($message)
                {
                    echo "[WARN] $message\n";
                }

                public function error($message)
                {
                    echo "[ERROR] $message\n";
                }

                public function call($command, $args = [])
                {
                    return 0;
                }
            };
        }

        return $this->command;
    }

    /**
     * Seed the application's database.
     *
     * HUMANO INSTALLER - Core System Setup
     * This seeder installs ONLY the essential components needed to run the system.
     * Additional features and demo data should be installed via packages or optional seeders.
     */
    public function run(): void
    {
        $this->getCommand()->info('🚀 HUMANO Installer - Starting Core System Setup...');

        // Publish billing migrations if not already published
        $this->publishBillingMigrations();

        // ============================================
        // PHASE 1: System Foundation
        // ============================================
        $this->getCommand()->info('');
        $this->getCommand()->info('📦 Phase 1: System Foundation');
        $this->call([
            RolesAndPermissionsSeeder::class,  // Roles básicos (admin, user, developer)
            ModuleSeeder::class,  // Módulos disponibles del sistema
            UserSeeder::class,  // Usuario admin inicial
            TaskStatusSeeder::class,  // Estados de tareas (TO_DO, IN_PROGRESS, etc)
            CoreModulesPermissionsSeeder::class,  // Permisos para módulos core
        ]);

        // ============================================
        // PHASE 2: Base Data (Required for modules to work)
        // ============================================
        $this->getCommand()->info('');
        $this->getCommand()->info('📊 Phase 2: Base System Data');
        $this->call([
            CurrencySeeder::class,  // Currencies (EUR, USD, etc)
            CountrySeeder::class,  // Countries
            LanguageSeeder::class,  // Base languages
            PaymentTypeSeeder::class,  // Payment types
            InvoiceTypeSeeder::class,  // Invoice types
            EnterpriseTaxStatusTypeSeeder::class,  // Tax status types
            EnterpriseTypeSeeder::class,  // Enterprise types
            EnterpriseStatusSeeder::class,  // Enterprise statuses
            EnterpriseDepartmentSeeder::class,  // Departments
            ContactStatusSeeder::class,  // Contact statuses
            SourceSeeder::class,  // Contact/document sources (Email, Phone, WhatsApp, etc)
            ContactSentimentSeeder::class,  // Sentiments
            ContactValorationSeeder::class,  // Valuations
            List60StatusesSeeder::class,  // List60 statuses
            ProjectStatusSeeder::class,  // Project statuses
            OpportunityStageSeeder::class,  // CRM opportunity pipeline stages
            UnitsSeeder::class,  // Units (words, minutes, etc)
            FareTypesSeeder::class,  // Fare types
            CategorySeeder::class,  // Base categories
            HostingProjectAndTaskCategoriesSeeder::class,  // Project & task categories (hosting)
            WebDevProjectAndTaskCategoriesSeeder::class,  // Project & task categories (web dev & infrastructure)
            PromptSeeder::class,  // Prompts (AI instructions by module_id)
            SubscriptionProductSeeder::class,  // Subscription products (Mailer, Mentoring, Hosting)
        ]);

        // ============================================
        // PHASE 3: Demo team (default)
        // Optional seeders, run only when needed:
        // - CasaLitoralDemoSeeder: php artisan db:seed --class=CasaLitoralDemoSeeder
        // - TeamHumanoSeeder / TeamRevisionAlphaSeeder
        // - FinancialProjectionHistorySeeder
        // ============================================
        $this->getCommand()->info('');
        $this->getCommand()->info('🎭 Phase 3: Demo Team');
        $this->call([
            TeamDemoSeeder::class,  // Demo team with basic data and all modules
            TextileProductsSeeder::class,  // Demo product catalogue (Ropa, Calzado, Accesorios + stores)
            DemoDataForTimeReportingSeeder::class,  // Projects with tasks (for API / time reporting)
            PostTypeSeeder::class,  // CMS core post types (post, page, attachment) per team
            DemoElectronicPaymentLinkSeeder::class,  // Unpaid ARS invoice + Mercado Pago syncs to test linking
        ]);

        $this->enableAllModulesOnDemoTeam();

        // Activity log was removed from the application

        $this->getCommand()->info('');
        $this->getCommand()->info('✅ HUMANO System installed successfully!');
        $this->printDefaultUsers();
        $this->getCommand()->info('');
        $this->getCommand()->info('📝 Next steps:');
        $this->getCommand()->info('   1. Import data: php artisan import:interactive --auto');
        $this->getCommand()->info('   2. Access at: '.config('app.url'));
        $this->getCommand()->info('   3. Optional Casa Litoral demo: php artisan db:seed --class=CasaLitoralDemoSeeder');
    }

    /**
     * Keep every catalog module enabled on the Demo team after Phase 3.
     */
    private function enableAllModulesOnDemoTeam(): void
    {
        $team = Team::query()->where('name', 'Demo')->orderBy('id')->first();

        if (! $team)
        {
            return;
        }

        foreach (Module::query()->orderBy('id')->pluck('key') as $moduleKey)
        {
            $team->enableModule($moduleKey);
        }
    }

    /**
     * List login users created by the default seed.
     */
    private function printDefaultUsers(): void
    {
        $this->getCommand()->info('');
        $this->getCommand()->info('👤 Default users:');

        $users = User::query()
            ->orderBy('id')
            ->get(['id', 'name', 'email']);

        foreach ($users as $user)
        {
            $roles = $user->getRoleNames()->implode(', ');
            $password = preg_match('/^demo-(admin|collab|employee)\d+@growhit\.net$/', (string) $user->email) === 1
                ? 'password'
                : 'Simplicity!';
            $this->getCommand()->info("   {$user->email}  {$user->name}  [{$roles}]  password: {$password}");
        }
    }

    /**
     * Publish billing migrations if needed
     */
    private function publishBillingMigrations(): void
    {
        // Check if billing tables exist
        if (! \Illuminate\Support\Facades\Schema::hasTable('invoices') || ! \Illuminate\Support\Facades\Schema::hasTable('payments'))
        {
            $this->getCommand()->info('📦 Publishing billing package migrations...');
            $this->getCommand()->call('vendor:publish', [
                '--tag' => 'humano-billing-migrations',
                '--force' => true,
            ]);
            $this->getCommand()->info('✅ Billing migrations published');

            $this->getCommand()->info('🔧 Running billing migrations...');
            $this->getCommand()->call('migrate');
            $this->getCommand()->info('✅ Billing migrations completed');
        }
    }
}
