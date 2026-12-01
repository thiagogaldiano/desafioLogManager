<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Infrastructure\Operations\Operator;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Hash;

final class ConfigureOperator extends Command
{
    protected $signature = 'ops:user {username : Nome de usuário do painel}';

    protected $description = 'Create an operator or reset their password and invalidate their sessions';

    public function handle(Connection $db): int
    {
        $username = (string) $this->argument('username');
        if (preg_match('/\A[A-Za-z0-9._-]{3,80}\z/', $username) !== 1) {
            $this->error('Use de 3 a 80 caracteres no usuário. Letras, números, ponto, hífen e sublinhado.');

            return self::INVALID;
        }

        $password = $this->secret('Senha do operador (12 a 72 bytes)');
        if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72
            || $password !== $this->secret('Confirme a senha')) {
            $this->error('A senha deve ter de 12 a 72 bytes e as duas entradas precisam ser iguais.');

            return self::INVALID;
        }

        $hash = Hash::make($password);
        $db->transaction(static function () use ($db, $username, $hash): void {
            $operator = Operator::query()->updateOrCreate(['username' => $username], ['password' => $hash]);
            $db->table('sessions')->where('user_id', $operator->getKey())->delete();
        });
        $this->info('Operador configurado.');

        return self::SUCCESS;
    }
}
