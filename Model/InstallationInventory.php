<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

use Composer\InstalledVersions;
use KramKit\AiAssistant\Model\OfflineCentral;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Framework\View\DesignInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use OutOfBoundsException;

class InstallationInventory
{
    public function __construct(
        private readonly OfflineCentral $offline,
        private readonly ComponentRegistrarInterface $registrar,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores,
        private readonly ProductMetadataInterface $product,
        private readonly DesignInterface $design,
        private readonly ThemeProviderInterface $themes
    ) {
    }

    public function hostname(): ?string
    {
        $store = $this->stores->getDefaultStoreView();
        if (!$store || !$store->getId()) {
            return null;
        }

        foreach ([Store::XML_PATH_SECURE_BASE_URL, Store::XML_PATH_UNSECURE_BASE_URL] as $path) {
            $value = $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $store->getCode());
            $parts = is_string($value) ? parse_url($value) : false;
            $hostname = strtolower(rtrim($parts['host'] ?? '', '.'));
            if (in_array($parts['scheme'] ?? '', ['https', 'http'], true)
                && !isset($parts['user']) && !isset($parts['pass'])
                && str_contains($hostname, '.') && !filter_var($hostname, FILTER_VALIDATE_IP)
                && filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            ) {
                return $hostname;
            }
        }

        return null;
    }

    public function payload(string $hostname): array
    {
        $modules = $this->offline->inventory();
        $extensions = array_values(array_unique(array_map('strtolower', get_loaded_extensions())));
        sort($extensions, SORT_STRING);

        return [
            'hostname' => $hostname,
            'modules' => (object)$modules,
            'runtime' => [
                'magento' => $this->version($this->product->getVersion()),
                'php' => $this->version(PHP_VERSION) ?? PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
                'extensions' => $extensions,
                'theme' => $this->theme(),
                'packages' => (object)$this->packages($modules),
            ],
        ];
    }

    private function theme(): ?string
    {
        $store = $this->stores->getDefaultStoreView();
        if (!$store || !$store->getId()) {
            return null;
        }
        $theme = $this->design->getConfigurationDesignTheme(Area::AREA_FRONTEND, ['store' => $store->getId()]);
        if (is_numeric($theme)) {
            try {
                $record = $this->themes->getThemeById((int)$theme);
            } catch (NoSuchEntityException) {
                return null;
            }
            $theme = $record && $record->getArea() === Area::AREA_FRONTEND ? $record->getThemePath() : null;
        }
        return is_string($theme) && strlen($theme) <= 140
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_.-]*(?:/[A-Za-z0-9][A-Za-z0-9_.-]*){0,2}$~D', $theme) === 1
            ? $theme : null;
    }

    private function packages(array $modules): array
    {
        $packages = [];
        $dependencies = [];
        $registered = [];
        foreach (array_keys($modules) as $module) {
            $path = $this->registrar->getPath(ComponentRegistrar::MODULE, $module);
            if (!$path || !is_readable($path . '/composer.json')) {
                continue;
            }

            $manifest = file_get_contents($path . '/composer.json', false, null, 0, 65537);
            $data = is_string($manifest) && strlen($manifest) <= 65536 ? json_decode($manifest, true, 16) : null;
            $package = $data['name'] ?? null;
            if (!Protocol::package($package) || !str_starts_with($package, 'kramkit/module-')) {
                continue;
            }

            $registered[$package] = $path;
            foreach (['require', 'conflict'] as $field) {
                $constraints = $data[$field] ?? [];
                if (is_array($constraints)) {
                    $dependencies += $constraints;
                }
            }
        }

        $metapackages = array_fill_keys(InstalledVersions::getInstalledPackagesByType('metapackage'), true);
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            if (!Protocol::package($package)
                || (!isset($dependencies[$package]) && !str_starts_with($package, 'kramkit/module-')
                    && !str_starts_with($package, 'magento/product-'))
            ) {
                continue;
            }

            // Composer also lists virtual packages that are satisfied by a provider.
            try {
                $path = InstalledVersions::getInstallPath($package);
                if (isset($registered[$package]) && ($path === null || realpath($path) !== realpath($registered[$package]))) {
                    continue;
                }
                if ($path !== null || isset($metapackages[$package])) {
                    $packages[$package] = $this->version(InstalledVersions::getPrettyVersion($package));
                }
            } catch (OutOfBoundsException) {
                continue;
            }
        }

        ksort($packages, SORT_STRING);
        return $packages;
    }

    private function version(mixed $version): ?string
    {
        return is_string($version) && preg_match('/^v?(\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.+-]+)?)$/D', $version, $parts) === 1
            && strlen($parts[1]) <= 64 ? $parts[1] : null;
    }
}
