<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FDWSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $modules = ['auth', 'core', 'datasus', 'storage'];

        // 1. Prepara a extensão e limpa servidores antigos
        $sql = 'CREATE EXTENSION IF NOT EXISTS postgres_fdw;';
        foreach ($modules as $module) {
            $serverName = config("fdw.{$module}.module");
            $sql .= "DROP SERVER IF EXISTS {$serverName} CASCADE;";
        }
        DB::unprepared($sql);

        // 2. Mapeamento das tabelas por módulo
        $tablesMap = [
            'auth' => 'users,permissions,roles,model_has_permissions,model_has_roles,role_has_permissions,modules,user_modules',
            'core' => 'patients,patient_cares,hospital_unities',
            'datasus' => 'competences,cids',
            'storage' => 'archives',
        ];

        // 3. Criação dinâmica dos SERVERS, USER MAPPINGS e IMPORT SCHEMA
        foreach ($tablesMap as $key => $tables) {
            $module   = config("fdw.{$key}.module");
            $host     = $this->escapeSql((string) config("fdw.{$key}.host"));
            $port     = $this->escapeSql((string) config("fdw.{$key}.port", '5432'));
            $database = $this->escapeSql((string) config("fdw.{$key}.database"));
            $user     = $this->escapeSql((string) config("fdw.{$key}.user"));
            $password = $this->escapeSql((string) config("fdw.{$key}.password"));

            // Garante que foreign tables antigas não causem conflito de duplicidade no IMPORT FOREIGN SCHEMA
            $tablesList = array_filter(array_map('trim', explode(',', $tables)));
            $dropForeignSql = '';
            foreach ($tablesList as $table) {
                $dropForeignSql .= "DROP FOREIGN TABLE IF EXISTS public.{$table} CASCADE;";
            }

            $sql  = $dropForeignSql;
            $sql .= "CREATE SERVER {$module} FOREIGN DATA WRAPPER postgres_fdw OPTIONS (host '{$host}', port '{$port}', dbname '{$database}');";
            $sql .= "CREATE USER MAPPING FOR CURRENT_USER SERVER {$module} OPTIONS (user '{$user}', password '{$password}');";
            $sql .= "ALTER SERVER {$module} OPTIONS (ADD updatable 'true');";
            $sql .= "IMPORT FOREIGN SCHEMA public LIMIT TO ({$tables}) FROM SERVER {$module} INTO public;";

            DB::unprepared($sql);
        }
    }

    private function escapeSql(string $value): string
    {
        return str_replace("'", "''", $value);
    }
}