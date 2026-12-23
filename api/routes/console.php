<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// Local development only: a SQLite copy of Postfix's mailserver schema, so the
// Email screens work without the server. Production uses the real MySQL tables.
Artisan::command('panel:dev-mail-db', function () {
    $path = database_path('mail.sqlite');
    @unlink($path);
    touch($path);
    $db = DB::connection('mail');
    $db->statement('CREATE TABLE virtual_domains (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL)');
    $db->statement('CREATE TABLE virtual_users (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL REFERENCES virtual_domains(id) ON DELETE CASCADE, password VARCHAR(106) NOT NULL, email VARCHAR(100) NOT NULL UNIQUE)');
    $db->statement('CREATE TABLE virtual_aliases (id INTEGER PRIMARY KEY AUTOINCREMENT, domain_id INTEGER NOT NULL REFERENCES virtual_domains(id) ON DELETE CASCADE, source VARCHAR(100) NOT NULL, destination VARCHAR(100) NOT NULL)');
    $db->table('virtual_domains')->insert([['name' => 'example.com'], ['name' => 'demo-shop.com']]);
    $db->table('virtual_users')->insert([
        ['domain_id' => 1, 'email' => 'info@example.com', 'password' => crypt('x', '$6$demo$')],
        ['domain_id' => 1, 'email' => 'sales@example.com', 'password' => crypt('x', '$6$demo$')],
    ]);
    $db->table('virtual_aliases')->insert([['domain_id' => 1, 'source' => 'hello@example.com', 'destination' => 'info@example.com']]);
    $this->info("Created {$path}");
})->purpose('Create a local SQLite copy of the mail schema (development only)');
