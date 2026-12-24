<?php

namespace CleanTalk\XF\Spam;

require_once \XF::getRootDirectory() . '/src/addons/CleanTalk/lib/autoload.php';

use Cleantalk\Common\Antispam\Cleantalk;
use Cleantalk\Common\Antispam\CleantalkRequest;
use Cleantalk\Custom\Funcs;

class Cleaner extends XFCP_Cleaner
{
    protected function writeLog()
    {
        parent::writeLog();

        // Return if the api key not exist
        if ( !isset($this->app->options()->ct_apikey) || empty($this->app->options()->ct_apikey) ) {
            return;
        }

        $hashes = array();

        // Spam cleaner actions: Delete spammer's messages
        if ( array_key_exists('post', $this->log) ) {
            $post = $this->log['post'];

            if ( isset($post['postIds']) && !empty($post['postIds']) ) {
                // Ensure postIds is a flat array of integers (handles nested arrays)
                $post_ids = array_map(function ($id) {
                    return is_array($id) ? (int)(reset($id)) : (int)$id;
                }, $post['postIds']);
                $post_ids = array_filter($post_ids);

                if ( !empty($post_ids) ) {
                    // Get users's posts hashes
                    $post_hashes = Funcs::getCtHashes($post_ids);
                    $hashes = array_merge($hashes, $post_hashes);
                }
            }
        }

        // Spam cleaner actions: Delete spammer's threads
        if ( array_key_exists('thread', $this->log) ) {
            $thread = $this->log['thread'];

            if ( isset($thread['threadIds']) && !empty($thread['threadIds']) ) {
                $db = \XF::db();

                // Ensure threadIds is a flat array of integers (handles nested arrays)
                $thread_ids = array_map(function ($id) {
                    return is_array($id) ? (int)(reset($id)) : (int)$id;
                }, $thread['threadIds']);
                $thread_ids = array_filter($thread_ids);

                if ( !empty($thread_ids) ) {
                    // Get first thread's posts IDs
                    $firs_post_ids = $db->fetchAllColumn(
                        'SELECT `first_post_id` FROM `xf_thread` WHERE `thread_id` IN (' . implode(
                            ',',
                            $thread_ids
                        ) . ')'
                    );

                    if ( isset($firs_post_ids) && !empty($firs_post_ids) ) {
                        // Get first thread's posts hashes
                        $thread_first_posts_hashes = Funcs::getCtHashes($firs_post_ids);
                        $hashes = array_merge($hashes, $thread_first_posts_hashes);
                    }
                }
            }
        }

        if ( $hashes ) {
            $hashes_str = '';
            foreach ( $hashes as $hash ) {
                $hashes_str .= $hash . ':0;';
            }

            if ( \XF::db()->inTransaction() ) {
                // XF writes the spam cleaner log inside the open cleanup transaction:
                // do not hold its row locks during the API call.
                \XF::runLater(function () use ($hashes_str) {
                    $this->ctSendFeedback($hashes_str);
                });
            } else {
                $this->ctSendFeedback($hashes_str);
            }
        }
    }

    private function ctSendFeedback($feedback_request)
    {
        $ct_request = new CleantalkRequest(array(
            // General
            'auth_key' => trim($this->app->options()->ct_apikey),
            // Additional
            'feedback' => $feedback_request,
        ));

        $ct = new Cleantalk();

        $ct->server_url = $this->app->options()->ct_server_url;
        $ct->work_url = $this->app->options()->ct_work_url;
        $ct->server_ttl = $this->app->options()->ct_server_ttl;
        $ct->server_changed = $this->app->options()->ct_server_changed;

        $ct->sendFeedback($ct_request);
    }
}
