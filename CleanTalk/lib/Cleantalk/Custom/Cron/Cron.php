<?php

namespace Cleantalk\Custom\Cron;

class Cron extends \Cleantalk\Common\Cron\Cron
{
    const LAST_START_OPTION = 'cleantalk_cron_last_start';

    /**
     * Atomically claims the current cron interval.
     * Concurrent requests that passed the interval check race here; only the one whose
     * compare-and-swap succeeds runs the cron, others skip without any further writes.
     *
     * @return bool
     */
    public function setCronLastStart()
    {
        $db = \XF::db();
        $last_start = $db->fetchOne(
            'SELECT option_value FROM xf_option WHERE option_id = ?',
            self::LAST_START_OPTION
        );

        if ( $last_start === false || time() - (int)$last_start <= $this->cron_execution_min_interval ) {
            return false;
        }

        return $db->update(
            'xf_option',
            array('option_value' => time()),
            'option_id = ? AND option_value = ?',
            array(self::LAST_START_OPTION, $last_start)
        ) === 1;
    }

    public function getDefaultTasks()
    {
        return [
            'sfw_update' => [
                'handler' => APBCT_CRON_HANDLER__SFW_UPDATE,
                'next_call' => time() + 60,
                'period' => 86400,
                'params' => [],
            ],
            'sfw_send_logs' => [
                'handler' => APBCT_CRON_HANDLER__SFW_LOGS,
                'next_call' => time() + 3600,
                'period' => 3600,
                'params' => [],
            ],
            'notice_paid_till' => [
                'handler' => APBCT_CRON_HANDLER__LICENSE_NOTICE,
                'next_call' => time() + 60,
                'period' => 86400,
                'params' => [],
            ],
        ];
    }
}
