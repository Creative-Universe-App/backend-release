<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->requireEmptyAccountStore();

        Schema::table('users', function (Blueprint $table) {
            $table->string('name', 150)->nullable()->change();
            $table->string('email', 254)->nullable()->change();
            $table->dropColumn('password');
            $table->foreignId('department_id')->nullable()->constrained();
            $table->string('whatsapp_number', 32)->nullable();
            $table->string('profile_picture_key', 500)->nullable();
            $table->timestamp('last_login_at')->nullable();
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->createMysqlIdentities();
        } else {
            // SQLite needs the credential CHECK constraints in the CREATE TABLE statement.
            DB::statement(<<<'SQL'
            CREATE TABLE auth_identities (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id),
                provider VARCHAR(20) NOT NULL,
                provider_subject VARCHAR(150) NOT NULL,
                username VARCHAR(150) NOT NULL,
                password_hash VARCHAR(255),
                UNIQUE (provider, provider_subject),
                CONSTRAINT auth_identities_subject_check CHECK (length(trim(provider_subject)) BETWEEN 1 AND 150),
                CONSTRAINT auth_identities_credentials_check CHECK (
                    (provider = 'local' AND password_hash IS NOT NULL AND length(trim(password_hash)) > 0)
                    OR (provider = 'doran' AND password_hash IS NULL)
                )
            )
            SQL);
        }
        Schema::table('auth_identities', function (Blueprint $table) {
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        $this->requireEmptyAccountStore();
        Schema::drop('auth_identities');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
            $table->dropColumn(['whatsapp_number', 'profile_picture_key', 'last_login_at']);
            $table->string('name')->change();
            $table->string('email')->change();
            $table->string('password');
        });
    }

    private function createMysqlIdentities(): void
    {
        $collation = DB::connection()->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
        Schema::create('auth_identities', function (Blueprint $table) use ($collation) {
            $table->collation($collation);
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('provider', 20);
            $table->string('provider_subject', 150);
            $table->string('username', 150);
            $table->string('password_hash')->nullable();
            $table->unique(['provider', 'provider_subject']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE auth_identities
                ADD CONSTRAINT auth_identities_subject_check CHECK (CHAR_LENGTH(TRIM(provider_subject)) BETWEEN 1 AND 150),
                ADD CONSTRAINT auth_identities_credentials_check CHECK (
                    (provider = 'local' AND password_hash IS NOT NULL AND CHAR_LENGTH(TRIM(password_hash)) > 0)
                    OR (provider = 'doran' AND password_hash IS NULL)
                )
            SQL);
    }

    private function requireEmptyAccountStore(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new LogicException('Account schema requires SQLite, MySQL, or MariaDB with enforced CHECK constraints.');
        }
        if ($driver !== 'sqlite') {
            $version = $connection->getServerVersion();
            if ($connection->isMaria()) {
                if (version_compare($version, '10.5.29', '<')
                    || (int) $connection->selectOne('SELECT @@SESSION.check_constraint_checks AS enabled')->enabled !== 1) {
                    throw new LogicException('Account schema requires MariaDB 10.5.29 or later with CHECK constraints enabled.');
                }
            } elseif (version_compare($version, '8.0.17', '<')) {
                throw new LogicException('Account schema requires MySQL 8.0.17 or later for enforced CHECK constraints and utf8mb4_0900_bin.');
            }
        }

        // Never discard a starter credential or provision login authority by inference.
        if (DB::table('users')->exists()) {
            throw new LogicException('Account schema transition requires an empty users table.');
        }
    }
};
