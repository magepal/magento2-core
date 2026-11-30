<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\Core\Model;

use Exception;
use InvalidArgumentException;
use Magento\Backend\Model\Session;
use Magento\Framework\App\Cache\Type\Config;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\Module\ModuleListInterface;

class Module
{
    const URL = "https://updates.magepal.com/extensions.json";
    const CACHE_KEY = 'magepal_extension_installed_list';
    const SESSION_KEY = 'magepal-core-notification-data';
    const DATA_VERSION = '1.0.5';
    const LIFE_TIME = 604800;

    /** @var int $updateCounter */
    protected $updateCounter = 0;

    /** @var string[] $ignoreList */
    private $ignoreList = [
        'MagePal_Core'
    ];

    /**  @var string */
    private $filterModule = 'MagePal_';

    private $composerJsonData = [];

    private $myExtensionList = [];

    private $outDatedExtensionList = [];

    /**
     * @var ModuleListInterface
     */
    private $moduleList;
    /**
     * @var ComponentRegistrarInterface
     */
    private $componentRegistrar;
    /**
     * @var ReadFactory
     */
    private $readFactory;
    /**
     * @var ClientFactory
     */
    private $httpClientFactory;
    /**
     * @var Config
     */
    private $cache;
    /**
     * @var Session
     */
    private $session;

    private $timeStamp;
    /**
     * @var array|mixed
     */
    private $latestVersions = [];

    /**
     * @param ModuleListInterface $moduleList
     * @param ComponentRegistrarInterface $componentRegistrar
     * @param ClientFactory $httpClientFactory
     * @param ReadFactory $readFactory
     * @param Config $cache
     * @param Session $session
     */
    public function __construct(
        ModuleListInterface $moduleList,
        ComponentRegistrarInterface $componentRegistrar,
        ClientFactory $httpClientFactory,
        ReadFactory $readFactory,
        Config $cache,
        Session $session
    ) {
        $this->moduleList  = $moduleList;
        $this->componentRegistrar = $componentRegistrar;
        $this->readFactory = $readFactory;
        $this->httpClientFactory = $httpClientFactory;
        $this->cache = $cache;
        $this->session = $session;
    }

    /**
     * @param string $needle
     * @param array $haystack
     * @param bool $defaultValue
     * @return bool|mixed
     */
    public function getArrayKeyIfExist($needle, $haystack, $defaultValue = false)
    {
        return $needle !== null && array_key_exists($needle, $haystack) ? $haystack[$needle] : $defaultValue;
    }

    /**
     * @return int
     */
    public function getUpdateCount()
    {
        $this->getOutDatedExtension();
        return $this->updateCounter;
    }

    /**
     * @return int
     */
    protected function getTimeStamp()
    {
        if (empty($this->timeStamp)) {
            $this->timeStamp = strtotime("now");
        }

        return $this->timeStamp;
    }

    /**
     * @return  int
     */
    protected function getTtl()
    {
        return $this->getTimeStamp() + 60 * 60 * 24;
    }

    /**
     * @return int
     */
    public function getCachedUpdateCount()
    {
        $now = $this->getTimeStamp();
        $hash = $this->getHash();
        $data = (array) $this->session->getData(self::SESSION_KEY);

        if (empty($data) || !is_array($data)
            || $this->getArrayKeyIfExist('hash', $data, '') !== $hash
            || $now > (int) $this->getArrayKeyIfExist('ttl', $data, 0)
        ) {
            $data = $this->setCountCache($this->getUpdateCount());
        }

        return (int) $data['count'] ?? 0;
    }

    /**
     * @param $amount
     * @return array
     */
    protected function setCountCache($amount)
    {
        $data = [
            'count' => $amount,
            'hash' => $this->getHash(),
            'ttl'  => $this->getTtl()
        ];

        $this->session->setData(self::SESSION_KEY, $data);
        return $data;
    }

    /**
     * @return string
     */
    public function getHash()
    {
        return hash('sha256', json_encode($this->getPostData()));
    }

    public function getProductFeed()
    {
        if (empty($this->latestVersions)) {
            $this->getOutDatedExtension();
        }

        return (array) $this->latestVersions;
    }

    /**
     * @return array
     */
    public function getOutDatedExtension()
    {
        if (empty($this->outDatedExtensionList)) {
            $data = $this->cache->load(self::CACHE_KEY);

            try {
                $dataObject = $data ? $this->decodeJson($data, true) : [];
            } catch (Exception $e) {
                $dataObject = [];
            }

            if (!$data
                || $this->getArrayKeyIfExist('data_version', $dataObject, 0) != self::DATA_VERSION
                || $this->getArrayKeyIfExist('hash', $dataObject, '')  !== $this->getHash()
            ) {
                $this->loadOutDatedExtensionCollection();
            } else {
                if (array_key_exists('count', $dataObject)) {
                    $this->updateCounter = $dataObject['count'];
                }

                if (array_key_exists('extensions', $dataObject)) {
                    $this->outDatedExtensionList = $dataObject['extensions'];
                }

                if (array_key_exists('latestVersions', $dataObject)) {
                    $this->latestVersions = $dataObject['latestVersions'];
                }
            }
        }

        return $this->outDatedExtensionList;
    }

    /**
     * @return array
     */
    public function loadOutDatedExtensionCollection()
    {
        try {
            $extensionList = $this->getMyExtensionList();
            $feed =  $this->callApi(self::URL, $this->getPostData());
            $this->latestVersions = $feed['extensions'] ?? [];
            $hasUpdate = false;

            foreach ($extensionList as $item) {
                $item['latest_version'] = $item['install_version'];
                $item['has_update'] = false;
                $item['url'] = 'https://www.magepal.com/extensions.com';
                $item['name'] = $this->getTitleFromModuleName($item['moduleName']);

                if ($item['composer_name'] !== null && array_key_exists($item['composer_name'], $this->latestVersions)) {
                    $latest = $this->latestVersions[$item['composer_name']];
                    $item['latest_version'] = $latest['latest_version'];
                    $item['has_update'] = version_compare($item['latest_version'], $item['install_version']) > 0;
                    $item['url'] = $latest['url'];
                    $item['name'] = $latest['name'] ?? $item['name'];

                    if ($item['has_update']) {
                        $this->updateCounter += 1;
                        $hasUpdate = true;
                    }
                }

                $this->outDatedExtensionList[] = $item;
            }

            if ($hasUpdate) {
                $this->setCountCache($this->updateCounter);
            }

            $dataObject = [
                'count' => $this->updateCounter,
                'extensions' => $this->outDatedExtensionList,
                'data_version' => self::DATA_VERSION,
                'hash' => $this->getHash(),
                'latestVersions' => $this->latestVersions
            ];

            $this->cache->save(json_encode($dataObject), self::CACHE_KEY, [], self::LIFE_TIME);
        } catch (Exception $e) {
            $this->outDatedExtensionList = [];
        }

        return $this->outDatedExtensionList;
    }

    /**
     * @param $moduleName
     * @return string
     */
    private function getTitleFromModuleName($moduleName)
    {
        $moduleName = str_replace($this->filterModule, '', $moduleName);
        return implode(
            ' ',
            preg_split(
                '/(?<=[a-z])(?=[A-Z])/x',
                $moduleName
            )
        );
    }

    /**
     * @return array
     */
    public function getPostData()
    {
        $result = [];
        foreach ($this->getMyExtensionList() as $key => $value) {
            $result[$key] = $value['install_version'] ?? '0.0.0';
        }

        return $result;
    }

    /**
     * @return array
     */
    public function getMyExtensionList()
    {
        if (empty($this->myExtensionList)) {
            foreach ($this->moduleList->getNames() as $name) {
                if (strpos((string) $name, $this->filterModule) !== false && !in_array($name, $this->ignoreList)) {
                    $composerName = $this->getInstalledComposerName($name);
                    if ($composerName) {
                        $this->myExtensionList[$composerName] = [
                            'moduleName' => $name,
                            'composer_name' => $composerName,
                            'install_version' => $this->getInstalledVersion($name),
                        ];
                    }
                }
            }
        }

        return $this->myExtensionList;
    }

    /**
     * @param $moduleName
     * @param bool $assoc
     * @return mixed
     */
    public function getLocalComposerData($moduleName, $assoc = false)
    {
        if (!array_key_exists($moduleName, $this->composerJsonData)) {
            $path = $this->componentRegistrar->getPath(
                ComponentRegistrar::MODULE,
                $moduleName
            );

            try {
                $directoryRead = $this->readFactory->create($path);
                $composerJsonData = $directoryRead->readFile('composer.json');
                $this->composerJsonData[$moduleName] = $this->decodeJson($composerJsonData, $assoc);
            } catch (Exception $e) {
                $this->composerJsonData[$moduleName] = [];
            }
        }

        return  $this->composerJsonData[$moduleName];
    }

    /**
     * @param $moduleName
     * @return mixed|string
     */
    public function getInstalledVersion($moduleName)
    {
        $version = '0.0.0';
        if ($data = $this->getLocalComposerData($moduleName, true)) {
            $version = $data['version'] ?? $version;
        }

        return $version;
    }

    /**
     * @param $moduleName
     * @return mixed|string
     */
    public function getInstalledComposerName($moduleName)
    {
        $name = '';
        if ($data = $this->getLocalComposerData($moduleName, true)) {
            $name = $data['name'] ?? '';
        }

        return $name;
    }

    /**
     * @param $data
     * @param $assoc
     * @return array|object
     * @throws InvalidArgumentException
     */
    public function decodeJson($data, $assoc = false)
    {
        $result = json_decode($data, $assoc);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new InvalidArgumentException("Unable to unserialize value. Error: " . json_last_error_msg());
        }

        if (!is_array($result) || !array_key_exists('version', $result)) {
            $result = [];
        }

        return $result;
    }

    /**
     * @param $url
     * @param $post
     * @return array
     */
    private function callApi($url, $post)
    {
        $allowedHosts = ['updates.magepal.com'];
        $parsed = parse_url($url, PHP_URL_HOST);
        if (!$parsed || !in_array($parsed, $allowedHosts, true)) {
            return [];
        }

        $client = $this->httpClientFactory->create();
        $client->setOption(CURLOPT_USERAGENT, 'MagePal-Core/1.0 (+https://www.magepal.com)');
        $client->setOption(CURLOPT_FOLLOWLOCATION, 0);
        $client->get($url. "?" . http_build_query($post));

        try {
            $result = $this->decodeJson($client->getBody(), true);
        } catch (Exception $e) {
            $result = [];
        }

        return $result;
    }
}
