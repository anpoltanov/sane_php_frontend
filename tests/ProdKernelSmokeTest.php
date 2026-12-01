<?php

declare(strict_types=1);

namespace App\Test;

use App\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class ProdKernelSmokeTest extends TestCase
{
    public function testProdKernelBootsWithoutSensioFrameworkExtraBundle(): void
    {
        if (empty($_SERVER['REDIS_URL']) && empty($_ENV['REDIS_URL'])) {
            $_SERVER['REDIS_URL'] = $_ENV['REDIS_URL'] = 'redis://127.0.0.1';
            putenv('REDIS_URL=redis://127.0.0.1');
        }

        $kernel = new Kernel('prod', false);
        $kernel->boot();

        try {
            $this->assertSame('prod', $kernel->getEnvironment());
            $this->assertFalse($kernel->isDebug());
            $this->assertFalse(
                class_exists(\Sensio\Bundle\FrameworkExtraBundle\EventListener\ControllerListener::class)
            );

            $container = $kernel->getContainer();
            $this->assertFalse($container->has('sensio_framework_extra.controller.listener'));
            $this->assertInstanceOf(
                EventDispatcherInterface::class,
                $container->get('event_dispatcher')
            );

            $containerFile = $kernel->getCacheDir().'/App_KernelProdContainer.php';
            $this->assertFileExists($containerFile);
            $dumped = file_get_contents($containerFile);
            $this->assertIsString($dumped);
            $this->assertStringNotContainsString('Sensio\\Bundle\\FrameworkExtraBundle', $dumped);
            $this->assertStringNotContainsString(
                'Symfony\\Component\\HttpKernel\\Debug\\FileLinkFormatter',
                $dumped
            );
        } finally {
            $kernel->shutdown();
        }
    }
}
