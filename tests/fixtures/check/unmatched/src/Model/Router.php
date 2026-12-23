<?php
// Synthetic fixture written for this repo.
namespace Acme\Unmatched\Model;

class Router
{
    public function __construct(private \Acme\Pkg\Model\Session $session, string $redirectPath = 'acme/route/start')
    {
    }

    public function go(\Magento\Framework\Controller\Result\Redirect $result): string
    {
        $result->setPath('checkout/onepage/success');
        $quote = $this->session->getQuote();
        $quote->getPayment();
        $this->session->getQuote()->getId();
        $local = $this->local();
        $local->run();
        return 'acme/settings/enabled';
    }

    private function local(): object
    {
        return $this;
    }

    public function getRedirectUrl(): string
    {
        return 'acme/route/redirect';
    }
}
