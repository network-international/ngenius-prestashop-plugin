<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

namespace NGenius\Traits;

use PrestaShop\PrestaShop\Adapter\SymfonyContainer;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

trait SessionAwareTrait
{
    /** @var SessionInterface|null */
    protected ?SessionInterface $session = null;

    /**
     * Retrieves the active Symfony SessionInterface.
     *
     * @return SessionInterface|null
     */
    protected function getSession(): ?SessionInterface
    {
        if ($this->session instanceof SessionInterface) {
            return $this->session;
        }

        try {
            $container = SymfonyContainer::getInstance();
            if ($container->has('session')) {
                $sess = $container->get('session');
                if ($sess instanceof SessionInterface) {
                    $this->session = $sess;
                    return $this->session;
                }
            }
        } catch (\Throwable $e) {

        }

        if (property_exists($this, 'context') && $this->context !== null) {
            try {
                $container = null;
                if (method_exists($this->context, 'getContainer')) {
                    $container = $this->context->getContainer();
                } elseif (property_exists($this->context, 'container') && $this->context->container instanceof ContainerInterface) {
                    $container = $this->context->container;
                }

                if ($container instanceof ContainerInterface && $container->has('session')) {
                    $sess = $container->get('session');
                    if ($sess instanceof SessionInterface) {
                        $this->session = $sess;
                        return $this->session;
                    }
                }
            } catch (\Throwable $e) {
                // Ignore context-related issues
            }
        }

        return null;
    }

    /**
     * Optional setter so callers can inject a real SessionInterface (recommended for services).
     */
    public function setSession(SessionInterface $session): void
    {
        $this->session = $session;
    }

    /**
     * Stores a checkout error for the shopper-facing validation controller.
     *
     * The Symfony session is not available on the storefront, so the message falls back to the
     * front-office cookie, which validation.php reads as well.
     */
    protected function addCheckoutError(string $message): void
    {
        $session = $this->getSession();
        if ($session) {
            $session->getFlashBag()->add('ngenius_errors', $message);

            return;
        }

        $cookie = \Context::getContext()->cookie ?? null;
        if ($cookie) {
            $cookie->ngenius_errors = $message;
            $cookie->write();
        }
    }
}
