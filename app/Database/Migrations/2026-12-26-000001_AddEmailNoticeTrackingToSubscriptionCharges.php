<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddEmailNoticeTrackingToSubscriptionCharges extends Migration
{
    public function up()
    {
        if (!$this->db->tableExists('system_subscription_charges')) {
            return;
        }

        $fields = [];
        if (!$this->db->fieldExists('last_email_notice_stage', 'system_subscription_charges')) {
            $fields['last_email_notice_stage'] = [
                'type' => 'VARCHAR',
                'constraint' => 20,
                'null' => true,
                'after' => 'last_sync_at',
            ];
        }
        if (!$this->db->fieldExists('last_email_notice_at', 'system_subscription_charges')) {
            $fields['last_email_notice_at'] = [
                'type' => 'DATETIME',
                'null' => true,
                'after' => 'last_email_notice_stage',
            ];
        }

        if (!empty($fields)) {
            $this->forge->addColumn('system_subscription_charges', $fields);
        }
    }

    public function down()
    {
        if (!$this->db->tableExists('system_subscription_charges')) {
            return;
        }

        foreach (['last_email_notice_at', 'last_email_notice_stage'] as $column) {
            if ($this->db->fieldExists($column, 'system_subscription_charges')) {
                $this->forge->dropColumn('system_subscription_charges', $column);
            }
        }
    }
}
