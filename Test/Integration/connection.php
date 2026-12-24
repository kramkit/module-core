<?php
declare(strict_types=1);

use KramKit\AiAssistant\Api\CentralInterface;
use KramKit\AiAssistant\Api\ChatConnectionInterface;
use KramKit\Core\Controller\Adminhtml\Connection\Index;
use KramKit\Core\Controller\Adminhtml\Connection\Manage;
use KramKit\Core\Model\EnvironmentKey;
use Magento\Backend\Model\Auth\Session;
use Magento\Backend\Model\Menu\Config;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\View\DesignInterface;
use Magento\User\Model\User;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__
    || getenv('KRAMKIT_ASSISTANT_TEST') !== 'disposable' || !is_file('app/bootstrap.php') || empty($argv[1])
) {
    throw new RuntimeException('Use a disposable Magento root and supply a fixture administrator ID.');
}

require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
if ($state->getMode() !== State::MODE_DEVELOPER) {
    throw new RuntimeException('Use developer mode for this test.');
}
$state->setAreaCode('adminhtml');
$om->configure($om->get(ConfigLoaderInterface::class)->load('adminhtml'));
$user = $om->create(User::class)->load((int)$argv[1]);
if (!$user->getId() || !$user->getIsActive()) {
    throw new RuntimeException('The fixture administrator must be active.');
}
$om->get(Session::class)->setUser($user)->refreshAcl($user);
$om->get(DesignInterface::class)->setDesignTheme('Magento/backend', 'adminhtml');
$om->get(RequestInterface::class)->setRouteName('kramkitcore')->setControllerName('connection')->setActionName('index');
if (!$om->get(Config::class)->getMenu()->get(Index::ADMIN_RESOURCE)?->isAllowed()
    || !$om->get(CentralInterface::class) instanceof ChatConnectionInterface
    || !$om->get(Manage::class) instanceof Manage
) {
    throw new RuntimeException('Check the Admin menu, role and connection dependencies.');
}

$seed = base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES));
putenv('KRAMKIT_CENTRAL_SIGNING_KEY=' . $seed);
try {
    $public = $om->get(EnvironmentKey::class)->publicKey();
    $fingerprint = substr(hash('sha256', base64_decode($public, true)), 0, 16);
    $page = $om->get(Index::class)->execute();
    $block = $page->getLayout()->getBlock('kramkit.core.connection');
    if (!$block) {
        throw new RuntimeException('The Admin connection layout did not create the authorized block.');
    }
    $html = $block->toHtml();
    $formKey = $om->get(FormKey::class)->getFormKey();
    $checks = [
        'public key' => $public, 'fingerprint' => $fingerprint, 'account link' => 'https://kramkit.com/account/',
        'form key' => 'name="form_key" value="' . $formKey . '"',
        'chat consent' => 'name="consent" value="1"', 'support consent' => 'name="support" value="1"',
        'masked entry' => 'type="password"', 'one-time code' => 'name="authorization_code"',
        'action' => 'kramkitcore/connection/manage', 'method' => 'method="post"',
    ];
    foreach ($checks as $name => $value) {
        if (!$value || !str_contains($html, $value)) {
            throw new RuntimeException('Missing connection element: ' . $name);
        }
    }
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $inputs = (new DOMXPath($document))->query('//input[@name="consent" or @name="support"]');
    if ($inputs->length !== 2) {
        throw new RuntimeException('Chat and support each require one permission control.');
    }
    foreach ($inputs as $input) {
        if ($input->getAttribute('type') !== 'checkbox' || $input->hasAttribute('checked')
            || $input->hasAttribute('required')
        ) {
            throw new RuntimeException('Support and chat permissions must be separate opt-ins.');
        }
    }
    if (str_contains($html, $seed)) {
        throw new RuntimeException('A private value reached the connection view.');
    }
    putenv('KRAMKIT_CENTRAL_SIGNING_KEY');
    $withoutKey = $block->toHtml();
    if (str_contains($withoutKey, 'name="authorization_code"') || str_contains($withoutKey, $public)) {
        throw new RuntimeException('Enrollment was offered without an environment key.');
    }
    echo "Admin connection menu, ACL, dependency injection, key isolation and enrollment form passed.\n";
} finally {
    putenv('KRAMKIT_CENTRAL_SIGNING_KEY');
}
