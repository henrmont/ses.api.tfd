<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FDWSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production') && ! config('fdw.allow_in_production', false)) {
            throw new RuntimeException('FDWSeeder bloqueado em production.');
        }

        $modules = ['auth', 'core', 'datasus', 'storage'];

        $dropServersSql = 'CREATE EXTENSION IF NOT EXISTS postgres_fdw;';
        foreach ($modules as $key) {
            $server = $this->escapeIdentifier((string) config("fdw.{$key}.module", $key));
            $dropServersSql .= "DROP SERVER IF EXISTS {$server} CASCADE;";
        }
        DB::unprepared($dropServersSql);

        $tablesMap = [
            'auth'    => 'users,permissions,roles,model_has_permissions,model_has_roles,role_has_permissions,modules,user_modules',
            'core'    => 'patients,patient_cares,hospital_unities',
            'datasus' => 'competences,cids',
            'storage' => 'archives',
        ];

        foreach ($tablesMap as $key => $tables) {
            $server   = $this->escapeIdentifier((string) config("fdw.{$key}.module", $key));
            $host     = $this->escapeSql((string) config("fdw.{$key}.host", ''));
            $port     = $this->escapeSql((string) config("fdw.{$key}.port", '5432'));
            $database = $this->escapeSql((string) config("fdw.{$key}.database", ''));
            $user     = $this->escapeSql((string) config("fdw.{$key}.user", ''));
            $password = $this->escapeSql((string) config("fdw.{$key}.password", ''));

            if ($host === '' || $database === '' || $user === '') {
                throw new RuntimeException("Configuração FDW incompleta para o módulo [{$key}].");
            }

            $tablesList = array_filter(array_map('trim', explode(',', $tables)));
            $dropTablesSql = '';
            foreach ($tablesList as $table) {
                $safeTable = $this->escapeIdentifier($table);
                $dropTablesSql .= "DROP FOREIGN TABLE IF EXISTS public.{$safeTable} CASCADE;";
            }

            $sql  = $dropTablesSql;
            $sql .= "CREATE SERVER {$server} FOREIGN DATA WRAPPER postgres_fdw OPTIONS (host '{$host}', port '{$port}', dbname '{$database}');";
            $sql .= "CREATE USER MAPPING FOR CURRENT_USER SERVER {$server} OPTIONS (user '{$user}', password '{$password}');";
            $sql .= "ALTER SERVER {$server} OPTIONS (ADD updatable 'true');";
            $sql .= "IMPORT FOREIGN SCHEMA public LIMIT TO ({$tables}) FROM SERVER {$server} INTO public;";

            DB::unprepared($sql);
        }
    }

    private function escapeSql(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    private function escapeIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}