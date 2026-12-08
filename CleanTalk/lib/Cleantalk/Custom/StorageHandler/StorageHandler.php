<?php

namespace Cleantalk\Custom\StorageHandler;

class StorageHandler implements \Cleantalk\Common\StorageHandler\StorageHandler
{
    public function getSetting($setting_name)
    {
        // Read live state: the XenForo options cache is a request-local snapshot.
        $setting_value = \XF::db()->fetchOne(
            'SELECT option_value FROM xf_option WHERE option_id = ?',
            $setting_name
        );

        return $setting_value === false ? null : json_decode($setting_value, true);
    }

    public function deleteSetting($setting_name)
    {
        return $this->saveSetting($setting_name, '');
    }

    public function saveSetting($setting_name, $setting_value)
    {
        if ( is_array($setting_value) ) {
            $setting_value = json_encode($setting_value);
            if ( $setting_value === false ) {
                throw new \UnexpectedValueException('CleanTalk storage JSON encoding failed: ' . json_last_error_msg());
            }
        }

        try {
            $saving_result = \Cleantalk\Custom\Funcs::getXF()->repository('XF:Option')->updateOption($setting_name, $setting_value);

            \Cleantalk\Custom\Funcs::getXF()->repository('XF:Option')->rebuildOptionCache();
        } catch ( \Throwable $e ) {
            \XF::logException($e, false, 'CleanTalk storage save failed: ');
            return false;
        }

        return $saving_result;
    }

    public static function getUpdatingFolder()
    {
        return \XF::getRootDirectory() . '/' . \Cleantalk\Custom\Funcs::getXF()->config('internalDataPath') . '/temp/cleantalk_fw_files/';
    }

    public static function getJsLocation()
    {
        // TODO: Implement getJsLocation() method.
    }
}
