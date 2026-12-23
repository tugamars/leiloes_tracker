<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

Artisan::command('archive:user {email} {--admin} {--name=} {--from-env : Ler a palavra-passe de ARCHIVE_USER_PASSWORD}', function (): int {
    $email = Str::lower(trim($this->argument('email')));
    $name = $this->option('name') ?? 'Utilizador';
    $password = $this->option('from-env') ? (getenv('ARCHIVE_USER_PASSWORD') ?: null) : $this->secret('Palavra-passe (mínimo 12 caracteres)');
    $validator = Validator::make(
        ['email' => $email, 'name' => $name, 'password' => $password],
        ['email' => 'required|email|max:254|unique:users,email', 'name' => 'required|string|max:255', 'password' => 'required|string|min:12|max:72'],
    );

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
    $user->role = $this->option('admin') ? 'admin' : 'reader';
    $user->save();
    $this->info('Conta criada.');

    return 0;
})->purpose('Criar uma conta de leitor ou administrador');

if (is_file(__DIR__.'/collector.php')) {
    require __DIR__.'/collector.php';
}
