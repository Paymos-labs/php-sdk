<?php

declare(strict_types=1);

namespace Paymos;

use Paymos\Http\CurlTransport;
use Paymos\Http\RetryPolicy;
use Paymos\Http\RetryingTransport;
use Paymos\Http\TransportInterface;
use Paymos\Resources\Balances;
use Paymos\Resources\Catalog;
use Paymos\Resources\Invoices;
use Paymos\Resources\PaymentChannelDeposits;
use Paymos\Resources\PaymentChannels;
use Paymos\Resources\Projects;
use Paymos\Resources\Rates;
use Paymos\Resources\Refunds;
use Paymos\Resources\System;
use Paymos\Resources\Withdrawals;

final class Client
{
    /** @var ClientConfig */
    private $config;

    /** @var TransportInterface */
    private $transport;

    /** @var callable */
    private $clock;

    public function __construct(ClientConfig $config, ?TransportInterface $transport = null, ?callable $clock = null)
    {
        $this->config = $config;
        $this->transport = $transport ?: new RetryingTransport(new CurlTransport(), RetryPolicy::default());
        $this->clock = $clock ?: static function () {
            return time();
        };
    }

    public function invoices()
    {
        return new Invoices($this->config, $this->transport, $this->clock);
    }

    public function withdrawals()
    {
        return new Withdrawals($this->config, $this->transport, $this->clock);
    }

    public function refunds(): Refunds
    {
        return new Refunds($this->config, $this->transport, $this->clock);
    }

    public function paymentChannels()
    {
        return new PaymentChannels($this->config, $this->transport, $this->clock);
    }

    /** The confirmed-deposit FEED — one page per call, no iterator; see PaymentChannelDeposits. */
    public function paymentChannelDeposits()
    {
        return new PaymentChannelDeposits($this->config, $this->transport, $this->clock);
    }

    public function balances()
    {
        return new Balances($this->config, $this->transport, $this->clock);
    }

    public function system()
    {
        return new System($this->config, $this->transport, $this->clock);
    }

    public function catalog(): Catalog
    {
        return new Catalog($this->config, $this->transport, $this->clock);
    }

    public function rates(): Rates
    {
        return new Rates($this->config, $this->transport, $this->clock);
    }

    public function projects(): Projects
    {
        return new Projects($this->config, $this->transport, $this->clock);
    }
}
