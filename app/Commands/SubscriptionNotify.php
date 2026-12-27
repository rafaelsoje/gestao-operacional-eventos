<?php

namespace App\Commands;

use App\Services\SubscriptionEmailService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class SubscriptionNotify extends BaseCommand
{
    protected $group       = 'Subscription';
    protected $name        = 'subscription:notify';
    protected $description = 'Envia notificação por e-mail sobre mensalidade (lembrete, vencida ou bloqueada) se ainda não enviada para o estágio atual.';

    public function run(array $params)
    {
        $result = (new SubscriptionEmailService())->sendPendingNoticeIfNeeded();

        if (!empty($result['sent'])) {
            CLI::write("E-mail ({$result['stage']}) enviado para {$result['recipient']}.", 'green');
            return;
        }

        CLI::write("Nenhum e-mail enviado ({$result['reason']}).", 'yellow');
    }
}
