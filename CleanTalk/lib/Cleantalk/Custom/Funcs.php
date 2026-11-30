<?php

namespace Cleantalk\Custom;

require_once \XF::getRootDirectory() . '/src/addons/CleanTalk/lib/autoload.php';

define('APBCT_TBL_FIREWALL_DATA', 'cleantalk_sfw');      // Table with firewall data.
define('APBCT_TBL_FIREWALL_LOG', 'cleantalk_sfw_logs'); // Table with firewall logs.
define('APBCT_TBL_AC_LOG', 'cleantalk_ac_log');   // Table with firewall logs.
define('APBCT_TBL_AC_UA_BL', 'cleantalk_ua_bl');    // Table with User-Agents blacklist.
define('APBCT_TBL_SESSIONS', 'cleantalk_sessions'); // Table with session data.
define('APBCT_SPAMSCAN_LOGS', 'cleantalk_spamscan_logs'); // Table with session data.
define('APBCT_SELECT_LIMIT', 5000); // Select limit for logs.
define('APBCT_WRITE_LIMIT', 5000); // Write limit for firewall data.

// Cron handlers specific names
if ( !defined('APBCT_CRON_HANDLER__SFW_UPDATE') ) {
    define('APBCT_CRON_HANDLER__SFW_UPDATE', '\Cleantalk\Custom\Funcs::sfwUpdate');
}
if ( !defined('APBCT_CRON_HANDLER__SFW_LOGS') ) {
    define('APBCT_CRON_HANDLER__SFW_LOGS', '\Cleantalk\Custom\Funcs::sfwSendLogs');
}
if ( !defined('APBCT_CRON_HANDLER__LICENSE_NOTICE') ) {
    define('APBCT_CRON_HANDLER__LICENSE_NOTICE', '\Cleantalk\Custom\Funcs::updateLicenseNotice');
}

use Cleantalk\Common\Firewall\Firewall;
use Cleantalk\Common\Firewall\Modules\Sfw;
use Cleantalk\Common\Mloader\Mloader;

class Funcs
{
    const CRON_LOCK_WAIT_TIMEOUT = 2;
    const MYSQL_ER_LOCK_WAIT_TIMEOUT = 1205;
    const MYSQL_ER_LOCK_DEADLOCK = 1213;

    /**
     * Sets the session innodb_lock_wait_timeout.
     *
     * @param int|null $timeout
     *
     * @return int|null Previous value, null if it could not be changed
     */
    private static function setDbLockWaitTimeout($timeout)
    {
        if ( $timeout === null ) {
            return null;
        }

        try {
            $db = \XF::db();
            $previous = $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
            $db->query('SET SESSION innodb_lock_wait_timeout = ' . (int)$timeout);
        } catch ( \Exception $e ) {
            return null;
        }

        return $previous === false ? null : (int)$previous;
    }

    public static function getXF()
    {
        if ( !\XF::app() ) {
            $fileDir = $_SERVER["DOCUMENT_ROOT"];

            if ( !file_exists($fileDir . '/src/XF.php') ) {
                return false;
            }

            require_once($fileDir . '/src/XF.php');

            \XF::start($fileDir);

            $app = \XF::setupApp('XF\Pub\App');
            $app->start();
            return $app;
        }

        return \XF::app();
    }

    public static function apbctRunCron()
    {
        /** @var \Cleantalk\Common\RemoteCalls\RemoteCalls $rc_class */
        $rc_class = Mloader::get('RemoteCalls');

        // The cron bookkeeping runs on every visitor request: never let it wait the full
        // innodb_lock_wait_timeout on its xf_option rows, skip this run instead.
        $default_lock_wait_timeout = self::setDbLockWaitTimeout(self::CRON_LOCK_WAIT_TIMEOUT);
        try {
            // Cron
            /** @var \Cleantalk\Common\Cron\Cron $cron_class */
            $cron_class = Mloader::get('Cron');
            $cron = new $cron_class();
            $cron_option_name = $cron->getCronOptionName();
            $storage = new \Cleantalk\Custom\StorageHandler\StorageHandler();
            $cron_option = $storage->getSetting($cron_option_name);
            // Old 2.x format stored {last_start, tasks}. Reset to the current task list.
            if ( empty($cron_option) || isset($cron_option['tasks']) ) {
                $cron->saveTasks($cron->getDefaultTasks());
            } elseif ( empty($cron_option['notice_paid_till']) ) {
                $cron->addTask('notice_paid_till', APBCT_CRON_HANDLER__LICENSE_NOTICE, 86400, time() + 60);
            } elseif ( isset($cron_option['notice_paid_till']['period']) && (int)$cron_option['notice_paid_till']['period'] !== 86400 ) {
                $cron->updateTask(
                    'notice_paid_till',
                    APBCT_CRON_HANDLER__LICENSE_NOTICE,
                    86400,
                    $cron_option['notice_paid_till']['next_call'],
                    isset($cron_option['notice_paid_till']['params']) ? $cron_option['notice_paid_till']['params'] : array()
                );
            }
            $tasks_to_run = $cron->checkTasks(); // Check for current tasks. Drop tasks inner counters.
        } catch ( \XF\Db\Exception $e ) {
            if ( !in_array((int)$e->getCode(), array(self::MYSQL_ER_LOCK_WAIT_TIMEOUT, self::MYSQL_ER_LOCK_DEADLOCK), true) ) {
                throw $e;
            }
            // Cron state rows are locked by another process: the next request will retry.
            return;
        } finally {
            self::setDbLockWaitTimeout($default_lock_wait_timeout);
        }

        if (
            !empty($tasks_to_run) && // There is tasks to run
            !$rc_class::check() && // Do not doing CRON in remote call action
            (
                !defined('DOING_CRON') ||
                (defined('DOING_CRON') && DOING_CRON !== true)
            )
        ) {
            $cron_res = $cron->runTasks($tasks_to_run);
            // Handle the $cron_res for errors here.
        }
    }

    public static function ctSetCookie()
    {
        // Cookie names to validate
        $cookie_test_value = array(
            'cookies_names' => array(),
            'check_value' => trim(self::getXF()->options()->ct_apikey),
        );
        // Pervious referer
        if ( !empty($_SERVER['HTTP_REFERER']) ) {
            setcookie('ct_prev_referer', $_SERVER['HTTP_REFERER'], 0, '/');
            $cookie_test_value['cookies_names'][] = 'ct_prev_referer';
            $cookie_test_value['check_value'] .= $_SERVER['HTTP_REFERER'];
        }

        // Cookies test
        $cookie_test_value['check_value'] = md5($cookie_test_value['check_value']);
        setcookie('ct_cookies_test', json_encode($cookie_test_value), 0, '/');
    }

    public static function sfwUpdate($api_key = '')
    {
        if ( empty($api_key) ) {
            $api_key = trim(self::getXF()->options()->ct_apikey);
            if ( empty($api_key) ) {
                return false;
            }
        }

        $fw_logs_table_name = APBCT_TBL_FIREWALL_LOG;

        $firewall = new Firewall($api_key, $fw_logs_table_name);

        $fw_updater = $firewall->getUpdater();

        if ( defined('APBCT_SFW_DIRECT_UPDATE') && APBCT_SFW_DIRECT_UPDATE ) {
            return $fw_updater->directUpdate();
        }

        $upd_res = $fw_updater->update();

        return $upd_res;
    }

    public static function sfwSendLogs($api_key = '')
    {
        if ( empty($api_key) ) {
            $api_key = trim(self::getXF()->options()->ct_apikey);
            if ( empty($api_key) ) {
                return false;
            }
        }

        $firewall = new Firewall($api_key, APBCT_TBL_FIREWALL_LOG);
        return $firewall->sendLogs();
    }

    public static function ctRemoteCalls()
    {
        // Remote calls
        /** @var \Cleantalk\Common\RemoteCalls\RemoteCalls $rc_class */
        $rc_class = Mloader::get('RemoteCalls');
        /** @var \Cleantalk\Common\StorageHandler\StorageHandler $storage_handler */
        $storage_handler = Mloader::get('StorageHandler');
        if ( $rc_class::check() ) {
            $remote_calls = new $rc_class(trim(self::getXF()->options()->ct_apikey), new $storage_handler());
            try {
                die($remote_calls->process());
            } catch ( \Cleantalk\Common\RemoteCalls\Exceptions\RemoteCallsException $exception ) {
                die('FAIL ' . json_encode(array('error' => $exception->getMessage())));
            }
        }
    }

    public static function sfwCheck()
    {
        $api_key = trim(self::getXF()->options()->ct_apikey);
        $fw_logs_table_name = APBCT_TBL_FIREWALL_LOG;
        $fw_data_table_name = APBCT_TBL_FIREWALL_DATA;

        try {
            $firewall = new Firewall($api_key, $fw_logs_table_name);

            $firewall->loadFwModule(
                new SFW($fw_logs_table_name, $fw_data_table_name)
            );

            $firewall->run();
        } catch ( \Exception $e ) {
            error_log('CleanTalk Firewall is not loaded: ' . $e->getMessage());
        }
    }

    /**
     * Retrieves CleanTalk hashes for the given post IDs.
     *
     * @param array $post_ids An array of post IDs for which to retrieve the CleanTalk hashes.
     * @return array An associative array where the keys are post IDs and the values are the corresponding CleanTalk hashes.
     */
    public static function getCtHashes($post_ids)
    {
        $db = \XF::db();
        $post_hashes = $db->fetchAllColumn(
            'SELECT hash FROM xf_cleantalk_ct_hash WHERE post_id IN (' . implode(',', $post_ids) . ')'
        );
        return $post_hashes;
    }

    /**
     * Sets the CleanTalk hash for a given post ID.
     *
     * @param int $post_id The ID of the post for which to set the CleanTalk hash.
     * @param string $ct_hash The CleanTalk hash to set for the given post ID.
     */
    public static function setCtHash($post_id, $ct_hash)
    {
        $db = \XF::db();
        $db->insert('xf_cleantalk_ct_hash', array('post_id' => $post_id, 'hash' => $ct_hash));
    }

    /**
     * Daily notice_paid_till refresh for renew/trial banners.
     *
     * @return bool
     */
    public static function updateLicenseNotice()
    {
        $api_key = trim(self::getXF()->options()->ct_apikey);
        if ( $api_key === '' ) {
            LicenseBanner::clear();
            return true;
        }

        $site_url = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        $npt_result = \Cleantalk\Common\Api\Api::methodNoticePaidTill($api_key, $site_url);
        $key_is_ok = is_array($npt_result)
            && empty($npt_result['error'])
            && empty($npt_result['error_message'])
            && !empty($npt_result['valid']);

        LicenseBanner::saveFromNoticePaidTill(is_array($npt_result) ? $npt_result : array(), $key_is_ok);

        return true;
    }
}
