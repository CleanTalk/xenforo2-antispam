<?php

namespace Cleantalk\Custom\Cron;

class Cron extends \Cleantalk\Common\Cron\Cron
{
    const LAST_START_OPTION = 'cleantalk_cron_last_start';

    /**
     * Atomically claims the current cron interval.
     * Concurrent requests that passed the interval check race here. A non-blocking named lock
     * lets only one of them touch the xf_option row, the others skip immediately instead of
     * queueing on the row lock. The compare-and-swap keeps the claim atomic on its own.
     *
     * @return bool
     */
    public function setCronLastStart()
    {
        $db = \XF::db();
        $lock_name = $this->getClaimLockName();

        try {
            $lock_acquired = (int)$db->fetchOne('SELECT GET_LOCK(?, 0)', $lock_name) === 1;
            if ( !$lock_acquired ) {
                return false;
            }
        } catch ( \XF\Db\Exception $e ) {
            // Named locks are unavailable: rely on the compare-and-swap only.
            $lock_acquired = false;
        }

        try {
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
        } finally {
            if ( $lock_acquired ) {
                $db->fetchOne('SELECT RELEASE_LOCK(?)', $lock_name);
            }
        }
    }

    /**
     * Named locks are server-wide: scope the name to the forum database (max 64 chars).
     *
     * @return string
     */
    private function getClaimLockName()
    {
        $db_config = \XF::app()->config('db');
        $db_name = isset($db_config['dbname']) ? $db_config['dbname'] : '';

        return 'cleantalk_cron_' . md5($db_name);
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
