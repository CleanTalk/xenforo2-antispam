<?php

namespace CleanTalk\Spam;

require_once \XF::getRootDirectory() . '/src/addons/CleanTalk/lib/autoload.php';

use Cleantalk\Common\Api\Api;

/**
 * Looks up what a CleanTalk hit actually refers to.
 *
 * check_newuser only says "spam" and gives a free-text comment. The block-list
 * API (spam_check) answers the questions a moderator needs: is the email or the
 * IP listed right now, how many sites reported it, when was the last report and
 * what kind of network is the IP (Tor, VPN, hosting, ISP)?
 */
class MatchDetails
{
    /** network_type values that are not ordinary residential connections */
    protected static $networkTypes = [
        'tor' => 'Tor exit node',
        'paid_vpn' => 'VPN/proxy',
        'hosting' => 'hosting/datacenter',
        'public' => 'ISP with high spam activity',
    ];

    /**
     * @return array{email: array|null, ip: array|null}
     */
    public static function fetch($apiKey, $ip, $email)
    {
        $result = ['email' => null, 'ip' => null];

        $apiKey = trim((string) $apiKey);
        $ip = trim((string) $ip);
        $email = trim((string) $email);

        if ($apiKey === '' || ($ip === '' && $email === '')) {
            return $result;
        }

        $records = [];
        if ($email !== '') {
            $records[] = $email;
        }
        if ($ip !== '') {
            $records[] = $ip;
        }

        try {
            $response = Api::methodSpamCheck($apiKey, $records);
        } catch (\Throwable $e) {
            return $result;
        }

        if (!is_array($response) || !isset($response['data']) || !is_array($response['data'])) {
            return $result;
        }

        $data = $response['data'];

        if ($email !== '' && isset($data[$email]) && is_array($data[$email])) {
            $result['email'] = self::normalise($data[$email], true);
        }
        if ($ip !== '' && isset($data[$ip]) && is_array($data[$ip])) {
            $result['ip'] = self::normalise($data[$ip], false);
        }

        return $result;
    }

    /**
     * Build details from fields CleanTalk may add to check_newuser.
     * Missing fields simply yield "not checked" rather than a wrong answer.
     */
    public static function fromResponse(array $vars)
    {
        $result = ['email' => null, 'ip' => null];

        $has = static function ($key) use ($vars) {
            return array_key_exists($key, $vars) && $vars[$key] !== null && $vars[$key] !== '';
        };

        if ($has('email_listed') || $has('email_reports') || $has('email_last_report')) {
            $result['email'] = [
                'listed' => !empty($vars['email_listed']),
                'reports' => isset($vars['email_reports']) ? (int) $vars['email_reports'] : 0,
                'last' => $vars['email_last_report'] ?? null,
                'type' => '',
                'disposable' => !empty($vars['email_disposable']),
            ];
        }

        if ($has('ip_listed') || $has('ip_reports') || $has('ip_last_report') || $has('ip_type')) {
            $type = isset($vars['ip_type']) && is_string($vars['ip_type']) ? strtolower($vars['ip_type']) : '';

            $result['ip'] = [
                'listed' => !empty($vars['ip_listed']),
                'reports' => isset($vars['ip_reports']) ? (int) $vars['ip_reports'] : 0,
                'last' => $vars['ip_last_report'] ?? null,
                'type' => $type,
            ];
        }

        return $result;
    }

    protected static function normalise(array $row, $isEmail)
    {
        $out = [
            'listed' => !empty($row['appears']),
            'reports' => isset($row['frequency']) ? (int) $row['frequency'] : 0,
            'last' => isset($row['updated']) && $row['updated'] ? (string) $row['updated'] : null,
            'type' => isset($row['network_type']) ? strtolower((string) $row['network_type']) : '',
        ];

        if ($isEmail) {
            $out['disposable'] = !empty($row['disposable_email']);
            $out['exists'] = array_key_exists('exists', $row) ? $row['exists'] : null;
        }

        return $out;
    }

    /**
     * Which field is the reason for the block, if it can be attributed.
     *
     * @return string 'email'|'ip'|'ip_unlisted'|''
     */
    public static function reason(array $details)
    {
        if (!empty($details['email']['listed'])) {
            return 'email';
        }
        if (!empty($details['ip']['listed'])) {
            return 'ip';
        }

        $type = isset($details['ip']['type']) ? $details['ip']['type'] : '';
        if ($type !== '' && isset(self::$networkTypes[$type])) {
            return 'ip_unlisted';
        }

        return '';
    }

    /**
     * Human readable summary for the spam log.
     */
    public static function summarise(array $details, $ip = null, $email = null)
    {
        $parts = [];

        $parts[] = self::describe('IP', $details['ip'], false, $ip);
        $parts[] = self::describe('Email', $details['email'], true, $email);

        return implode('. ', $parts) . '.';
    }

    protected static function describe($label, $data, $isEmail, $value = null)
    {
        $name = $value !== null && $value !== '' ? sprintf('%s %s', $label, $value) : $label;

        if (!$data) {
            return sprintf('%s not checked', $name);
        }

        if (empty($data['listed']) && empty($data['reports'])) {
            $extra = [];
            if (!empty($data['type']) && isset(self::$networkTypes[$data['type']])) {
                $extra[] = self::$networkTypes[$data['type']];
            }

            return sprintf('%s not listed%s', $name, $extra ? ' (' . implode(', ', $extra) . ')' : '');
        }

        $bits = [];

        $bits[] = !empty($data['listed'])
            ? sprintf('%s listed now', $name)
            : sprintf('%s not listed now', $name);

        if (!empty($data['type']) && isset(self::$networkTypes[$data['type']])) {
            $bits[] = self::$networkTypes[$data['type']];
        }

        if (!empty($data['reports'])) {
            $bits[] = sprintf('%d report%s', $data['reports'], $data['reports'] == 1 ? '' : 's');
        }

        if (!empty($data['last'])) {
            $time = strtotime($data['last']);
            if ($time) {
                $bits[] = 'last ' . \XF::language()->date($time, 'd M Y');
            }
        }

        if ($isEmail && !empty($data['disposable'])) {
            $bits[] = 'disposable address';
        }

        $head = array_shift($bits);

        return $bits ? $head . ' (' . implode(', ', $bits) . ')' : $head;
    }
}
