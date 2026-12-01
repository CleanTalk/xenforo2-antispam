<?php

namespace CleanTalk\XF\Spam\Checker;

require_once \XF::getRootDirectory() . '/src/addons/CleanTalk/lib/autoload.php';

use Cleantalk\Common\Antispam\Cleantalk;
use Cleantalk\Common\Antispam\CleantalkRequest;
use Cleantalk\Common\Helper\Helper as CleantalkHelper;
use CleanTalk\Spam\MatchDetails;

class CleanTalkUser extends \XF\Spam\Checker\AbstractProvider implements \XF\Spam\Checker\UserCheckerInterface
{
    protected function getType()
    {
        return 'CleanTalkUser';
    }

    public function check(\XF\Entity\User $user, array $extraParams = [])
    {
        $decision = 'allowed';

        try {
            $isSpam = $this->isSpam($user, $extraParams);
            if ( isset($isSpam['decision']) ) {
                $senderIp = isset($isSpam['ip']) ? $isSpam['ip'] : '';

                $details = MatchDetails::fromResponse(isset($isSpam['response']) ? $isSpam['response'] : []);

                if ( !$details['ip'] && !$details['email'] ) {
                    $details = MatchDetails::fetch($this->getApiKey(), $senderIp, $user->email);
                }

                $reason = MatchDetails::reason($details);

                $decision = $this->decide($reason, $isSpam);

                if ( $details['ip'] || $details['email'] ) {
                    $this->logDetail('cleantalk_match_details', [
                        'details' => MatchDetails::summarise($details, $senderIp, $user->email),
                    ]);
                } else {
                    $codes = !empty($isSpam['codes']) ? ' [' . implode(', ', $isSpam['codes']) . ']' : '';
                    $this->logDetail('cleantalk_matched_x', [
                        'matches' => 'Reason: ' . $isSpam['reason'] . $codes
                    ]);
                }
            }
        } catch ( \GuzzleHttp\Exception\RequestException $e ) {
            $this->app()->logException($e, false, 'CleanTalk error: ');
        } catch ( \InvalidArgumentException $e ) {
            $this->app()->logException($e, false, 'CleanTalk service error: ');
        }

        $this->logDecision($decision);
    }

    /**
     * Admin choice per reason, falling back to the board-wide block type.
     */
    protected function decide($reason, array $isSpam)
    {
        $options = $this->app->options();

        $map = [
            'email' => 'ct_action_email',
            'ip' => 'ct_action_ip',
            'ip_unlisted' => 'ct_action_ip_unlisted',
        ];

        if ( $reason !== '' && isset($map[$reason]) ) {
            $action = (string) $options->{$map[$reason]};
            if ( $action === 'allow' ) {
                return 'allowed';
            }
            if ( $action === 'moderate' ) {
                return 'moderated';
            }
            if ( $action === 'reject' ) {
                return 'denied';
            }
        }

        switch ( $options->ct_block_type ) {
            case 'rejected':
                return 'denied';
            case 'moderate':
                return 'moderated';
            case 'automoderate':
                return !empty($isSpam['stop_queue']) ? 'denied' : 'moderated';
        }

        return 'allowed';
    }

    protected function isSpam(\XF\Entity\User $user, $extraParams)
    {
        $decision = null;

        $page_set_timestamp = (isset($_COOKIE['ct_ps_timestamp']) ? $_COOKIE['ct_ps_timestamp'] : 0);
        $js_timezone = (isset($_COOKIE['ct_timezone']) ? $_COOKIE['ct_timezone'] : '');
        $first_key_timestamp = (isset($_COOKIE['ct_fkp_timestamp']) ? $_COOKIE['ct_fkp_timestamp'] : '');
        $pointer_data = (isset($_COOKIE['ct_pointer_data']) ? json_decode($_COOKIE['ct_pointer_data']) : '');
        $event_token = isset($_POST['ct_bot_detector_event_token']) ? $_POST['ct_bot_detector_event_token'] : '';

        $sender_info = json_encode(
            array(
                'REFFERRER' => (isset($_SERVER['HTTP_REFERER'])) ? htmlspecialchars((string)$_SERVER['HTTP_REFERER']) : null,
                'post_url' => (isset($_SERVER['HTTP_REFERER'])) ? htmlspecialchars((string)$_SERVER['HTTP_REFERER']) : null,
                'USER_AGENT' => (isset($_SERVER['HTTP_USER_AGENT'])) ? htmlspecialchars((string)$_SERVER['HTTP_USER_AGENT']) : null,
                'js_timezone' => $js_timezone,
                'mouse_cursor_positions' => $pointer_data,
                'key_press_timestamp' => $first_key_timestamp,
                'page_set_timestamp' => $page_set_timestamp,
                'cookies_enabled' => $this->ctCookiesTest(),
                'REFFERRER_PREVIOUS' => isset($_COOKIE['ct_prev_referer']) ? $_COOKIE['ct_prev_referer'] : null,
            )
        );

        $plugin_version = $this->app()->addOnManager()->getById('CleanTalk')->getJsonVersion();

        $ct = new Cleantalk();
        $ct->server_url = $this->app->options()->ct_server_url;
        $ct->work_url = $this->app->options()->ct_work_url;
        $ct->server_ttl = $this->app->options()->ct_server_ttl;
        $ct->server_changed = $this->app->options()->ct_server_changed;

        $ct_request = new CleantalkRequest();
        $ct_request->auth_key = $this->getApiKey();
        $ct_request->sender_email = $user->email;
        $ct_request->sender_nickname = $user->username;
        $ct_request->event_token = $event_token;
        $ct_request->sender_ip = CleantalkHelper::ipGet('real', false);
        $ct_request->x_forwarded_for = CleantalkHelper::ipGet('x_forwarded_for', false);
        $ct_request->x_real_ip = CleantalkHelper::ipGet('x_real_ip', false);
        $ct_request->agent = 'xenforo2-' . $plugin_version['version_id'];
        $ct_request->js_on = (isset($_POST['ct_checkjs']) && $_POST['ct_checkjs'] == date("Y")) ? 1 : 0;
        $ct_request->submit_time = time() - intval($page_set_timestamp);
        $ct_request->sender_info = $sender_info;

        if ( $ct_request->sender_email != '' ) {
            $ct_result = $ct->isAllowUser($ct_request);
            //Set fastest server
            if ( $ct->server_change ) {
                $this->app->repository('XF:Option')->updateOption('ct_work_url', $ct->work_url);
                $this->app->repository('XF:Option')->updateOption('ct_server_ttl', $ct->server_ttl);
                $this->app->repository('XF:Option')->updateOption('ct_server_changed', time());
            }

            if ( $ct_result->errno == 0 && $ct_result->allow == 0 ) {
                $decision['decision'] = true;
                $decision['stop_queue'] = $ct_result->stop_queue;
                $decision['reason'] = $ct_result->comment;
                $decision['ip'] = $ct_request->sender_ip;
                $decision['codes'] = $ct_result->codes;
                $decision['response'] = get_object_vars($ct_result);
            }
        }

        return $decision;
    }

    public function submit(\XF\Entity\User $user, array $extraParams = [])
    {
        return;
    }

    protected function ctCookiesTest()
    {
        if ( isset($_COOKIE['ct_cookies_test']) ) {
            $cookie_test = json_decode(stripslashes($_COOKIE['ct_cookies_test']), true);

            $check_srting = $this->getApiKey();
            foreach ( $cookie_test['cookies_names'] as $cookie_name ) {
                $check_srting .= isset($_COOKIE[$cookie_name]) ? $_COOKIE[$cookie_name] : '';
            }
            unset($cokie_name);

            if ( $cookie_test['check_value'] == md5($check_srting) ) {
                return 1;
            } else {
                return 0;
            }
        } else {
            return null;
        }
    }

    protected function getApiKey()
    {
        return trim($this->app->options()->ct_apikey);
    }
}
