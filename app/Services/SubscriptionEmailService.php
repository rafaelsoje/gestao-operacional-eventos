<?php

namespace App\Services;

use App\Models\Logs;
use App\Models\SystemSubscriptionCharge;
use App\Models\Users;

class SubscriptionEmailService
{
    private const STAGE_ORDER = [
        'warning' => 1,
        'overdue' => 2,
        'blocked' => 3,
    ];

    public function __construct(
        private ?SystemSubscriptionService $subscriptionService = null
    ) {
        $this->subscriptionService ??= new SystemSubscriptionService();
    }

    /**
     * Avalia a cobrança em aberto mais antiga e envia o e-mail correspondente ao estágio atual,
     * garantindo no máximo 1 envio por estágio (warning, overdue, blocked) por competência.
     *
     * @return array{sent:bool,stage:?string,reason:string,recipient?:string}
     */
    public function sendPendingNoticeIfNeeded(?callable $mailer = null): array
    {
        if (!$this->subscriptionService->isEnabled()) {
            return ['sent' => false, 'stage' => null, 'reason' => 'subscription_disabled'];
        }

        $charge = $this->subscriptionService->payableCharge(true);
        if (!$charge) {
            return ['sent' => false, 'stage' => null, 'reason' => 'no_open_charge'];
        }

        $state = $this->subscriptionService->subscriptionState();
        $stage = $this->resolveNoticeStage($state);
        if ($stage === null) {
            return ['sent' => false, 'stage' => null, 'reason' => 'outside_notice_window'];
        }

        $lastStage = (string)($charge->last_email_notice_stage ?? '');
        if ($lastStage !== '' && (self::STAGE_ORDER[$lastStage] ?? 0) >= (self::STAGE_ORDER[$stage] ?? 0)) {
            $canRepeatBlocked = $stage === 'blocked'
                && $lastStage === 'blocked'
                && !empty($charge->last_email_notice_at)
                && strtotime((string)$charge->last_email_notice_at) <= strtotime('-7 days');

            if (!$canRepeatBlocked) {
                return ['sent' => false, 'stage' => $stage, 'reason' => 'already_notified'];
            }
        }

        $recipient = $this->resolveRecipient();
        $emailData = $this->buildEmailContent($charge, $state, $stage, $recipient['name']);

        $sendFn = $mailer ?? static function (string $to, string $subject, string $html, string $headers): bool {
            return mail($to, $subject, $html, $headers);
        };

        $encodedSubject = '=?UTF-8?B?' . base64_encode($emailData['subject']) . '?=';
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=UTF-8\r\n";
        $headers .= "From: Rafael Soje <contato@rafaelsoje.com>\r\n";

        if (!$sendFn($recipient['email'], $encodedSubject, $emailData['html'], $headers)) {
            return ['sent' => false, 'stage' => $stage, 'reason' => 'mail_failed', 'recipient' => $recipient['email']];
        }

        (new SystemSubscriptionCharge())->update((int)$charge->id, [
            'last_email_notice_stage' => $stage,
            'last_email_notice_at' => date('Y-m-d H:i:s'),
        ]);

        (new Logs())->insert([
            'title' => 'AVISO DE MENSALIDADE POR E-MAIL',
            'description' => "Enviado e-mail ({$stage}) da competência {$charge->month_ref} para {$recipient['email']} em " . date('Y-m-d H:i:s'),
        ]);

        return ['sent' => true, 'stage' => $stage, 'reason' => 'sent', 'recipient' => $recipient['email']];
    }

    public function resolveNoticeStage(array $state): ?string
    {
        if (!empty($state['blocked'])) {
            return 'blocked';
        }
        if ((int)($state['days_overdue'] ?? 0) > 0) {
            return 'overdue';
        }
        if (!empty($state['warning'])) {
            return 'warning';
        }

        return null;
    }

    /**
     * @return array{name:string,email:string}
     */
    private function resolveRecipient(): array
    {
        $envEmail = trim((string)env('SUBSCRIPTION_NOTICE_EMAIL', ''));
        $envName = trim((string)env('SUBSCRIPTION_NOTICE_NAME', ''));
        if ($envEmail !== '') {
            return [
                'email' => $envEmail,
                'name' => $envName !== '' ? $envName : 'Guilherme',
            ];
        }

        $user = (new Users())
            ->select('name, email')
            ->where('role', 'admin')
            ->like('name', 'Guilherme')
            ->first();

        if ($user && !empty($user->email)) {
            $firstName = explode(' ', trim((string)$user->name))[0] ?: 'Guilherme';
            return [
                'email' => (string)$user->email,
                'name' => $firstName,
            ];
        }

        return [
            'email' => 'operacional@exc.rio.br',
            'name' => 'Guilherme',
        ];
    }

    /**
     * @return array{subject:string,html:string}
     */
    private function buildEmailContent(object $charge, array $state, string $stage, string $clientName): array
    {
        $ref = $this->subscriptionService->monthLabel((string)($charge->month_ref ?? date('Y-m')));
        $valor = 'R$ ' . number_format((float)($charge->amount ?? 65), 2, ',', '.');
        $dueDate = !empty($charge->due_date) ? date('d/m/Y', strtotime((string)$charge->due_date)) : date('d/m/Y');
        $blockDate = !empty($state['block_date']) ? date('d/m/Y', strtotime((string)$state['block_date'])) : $dueDate;
        $blockDateShort = !empty($state['block_date']) ? date('d/m', strtotime((string)$state['block_date'])) : $dueDate;
        $linkPagamento = rtrim((string)env('app.baseURL', 'https://audiovisual.rafaelsoje.com'), '/') . '/assinatura';

        if ($stage === 'blocked') {
            $subject = "Acesso temporariamente suspenso: Mensalidade de {$ref} pendente – Gestão Operacional";
            $cor = '#dc2626';
            $badge = 'Acesso Temporariamente Suspenso';
            $msg1 = "O acesso ao sistema <strong>Gestão Operacional</strong> foi temporariamente suspenso devido à pendência da mensalidade de <strong>{$ref}</strong>.";
            $msg2 = 'Assim que o pagamento for realizado pelo Pix abaixo ou pelo painel, o sistema reconhecerá a compensação e liberará seu acesso automaticamente.';
        } elseif ($stage === 'overdue') {
            $subject = "Aviso: Mensalidade de {$ref} vencida (acesso ativo até {$blockDateShort}) – Gestão Operacional";
            $cor = '#d97706';
            $badge = 'Mensalidade Vencida';
            $msg1 = "Notamos que a mensalidade de <strong>{$ref}</strong> venceu em <strong>{$dueDate}</strong> e ainda consta em aberto.";
            $msg2 = "Seu acesso ao sistema continua funcionando normalmente durante o período de tolerância até <strong>{$blockDate}</strong>. Regularize antes dessa data para evitar interrupções.";
        } else {
            $subject = "Lembrete: Mensalidade de {$ref} disponível para pagamento – Gestão Operacional";
            $cor = '#0057b7';
            $badge = 'Lembrete de Mensalidade';
            $msg1 = "Passando para lembrar que a mensalidade do sistema <strong>Gestão Operacional</strong> referente a <strong>{$ref}</strong> já está disponível para pagamento.";
            $msg2 = 'Para sua comodidade, você pode realizar o pagamento via Pix diretamente pelos dados abaixo ou pelo painel antes do vencimento.';
        }

        $pixPayload = trim((string)($charge->pix_payload ?? ''));
        $qrCodeBase64 = trim((string)($charge->pix_qr_code ?? ''));
        $blocoQrCode = '';
        if ($qrCodeBase64 !== '') {
            $src = str_starts_with($qrCodeBase64, 'data:image')
                ? $qrCodeBase64
                : 'data:image/png;base64,' . $qrCodeBase64;
            $blocoQrCode = '<div style="display:inline-block;padding:8px;background:#fff;border:1px solid #e5e7eb;border-radius:6px;margin-bottom:8px;">'
                . '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="QR Code Pix" width="160" height="160" style="display:block;" />'
                . '</div>';
        } elseif ($pixPayload !== '') {
            $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=' . rawurlencode($pixPayload);
            $blocoQrCode = '<div style="display:inline-block;padding:8px;background:#fff;border:1px solid #e5e7eb;border-radius:6px;margin-bottom:8px;">'
                . '<img src="' . $qrUrl . '" alt="QR Code Pix" width="160" height="160" style="display:block;" />'
                . '</div>';
        }

        $templatePath = APPPATH . 'Views/emails/subscription_notice.html';
        $html = is_file($templatePath) ? (string)file_get_contents($templatePath) : '<p>{{mensagem_principal}}</p>';

        $html = strtr($html, [
            '{{titulo_email}}' => $badge,
            '{{cor_destaque}}' => $cor,
            '{{nome_cliente}}' => htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8'),
            '{{badge_status}}' => $badge,
            '{{mensagem_principal}}' => $msg1,
            '{{mensagem_secundaria}}' => $msg2,
            '{{referencia}}' => $ref,
            '{{valor}}' => $valor,
            '{{vencimento}}' => $dueDate,
            '{{data_bloqueio}}' => $blockDate,
            '{{link_pagamento}}' => $linkPagamento,
            '{{bloco_qr_code}}' => $blocoQrCode,
            '{{pix_copia_cola}}' => $pixPayload !== '' ? htmlspecialchars($pixPayload, ENT_QUOTES, 'UTF-8') : 'Disponível no painel em /assinatura',
            '{{ano_atual}}' => date('Y'),
            '{{nome_da_empresa}}' => 'Gestão Operacional',
        ]);

        return ['subject' => $subject, 'html' => $html];
    }
}
