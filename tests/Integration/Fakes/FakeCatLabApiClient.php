<?php

namespace Tests\Integration\Fakes;

use CatLab\Accounts\Client\ApiClient;

class FakeCatLabApiClient extends ApiClient
{
    public $createOrderCalls = [];
    public $sendEmailCalls = [];
    public $orderStatus = 'PENDING';
    public $nextOrderId = 4242;
    public $refundOrderCalls = [];
    public $nextRefundToken = 'faketoken0123456789abcd';
    public $refundStatus = 'REFUNDED';

    /** @var \Throwable|null thrown by refundOrder() to simulate accounts failing (409, 429, timeout, ...) */
    public $refundOrderException = null;

    /**
     * @var \Throwable|null thrown by getOrder() when called without
     * `$expanded` -- i.e. by Order::synchronize() -- to simulate accounts
     * staying unreachable through the re-sync that follows a failed
     * refundOrder() call, rather than conveniently recovering in between.
     * The expanded lookup (the live reference/amount check made before the
     * refund is attempted) is left alone, same as a real outage that starts
     * only once the refund call itself goes out.
     */
    public $getOrderException = null;

    /**
     * @var \Throwable|null thrown by getOrder() when called *with*
     * `$expanded` -- i.e. by the refund confirmation page (GET) and by
     * processRefund()'s pre-flight reference/amount check (POST) -- to
     * simulate accounts being unreachable for that call specifically,
     * independently of $getOrderException above.
     */
    public $getOrderExpandedException = null;

    /**
     * @var float|null the live price getOrder() reports. Set to null to
     * simulate accounts returning no price for the order.
     */
    public $price = 10.0;

    public $accountLinkCalls = [];
    /** @var \Throwable|null thrown by getAccountLink() when set */
    public $accountLinkException;

    public function __construct()
    {
        parent::__construct(null);
    }

    /** @var \Throwable|null thrown by createOrder() to simulate accounts failing */
    public $createOrderException = null;

    public function createOrder($data)
    {
        if ($this->createOrderException) {
            throw $this->createOrderException;
        }

        $this->createOrderCalls[] = $data;

        return [
            'id' => $this->nextOrderId,
            'payUrl' => 'https://pay.example.com/order/' . $this->nextOrderId,
            'refundToken' => $this->nextRefundToken,
        ];
    }

    public function getOrder($id, $expanded = false)
    {
        if ($expanded && $this->getOrderExpandedException) {
            throw $this->getOrderExpandedException;
        }

        if ($this->getOrderException && !$expanded) {
            throw $this->getOrderException;
        }

        $order = [
            'id' => $id,
            'status' => $this->orderStatus,
            'price' => $this->price,
            'reference' => 'TEST-' . $id,
        ];

        if ($expanded) {
            // Shape of accounts' ?expanded=1 payload, as far as the order
            // views read it (orders/view.blade.php iterates `items`).
            $order['items'] = [
                [ 'name' => 'Test ticket', 'amount' => 1, 'price' => 8.26, 'vat' => 1.74 ],
            ];
            $order['originalItems'] = $order['items'];
            $order['originalPrice'] = 10.0;
            $order['discount'] = 0.0;
            $order['vat'] = 1.74;
            $order['price_novat'] = 8.26;
        }

        return $order;
    }

    /** @var \Throwable|null thrown by sendEmail() to simulate accounts failing (429, timeout, ...) */
    public $sendEmailException = null;

    /** @var \App\Models\User|null the user the factory last built a client for */
    public $currentUser = null;

    /** @var \Throwable|null thrown only for a call that carries attachments (accounts refusing the file) */
    public $sendEmailExceptionWithAttachments = null;

    /** @var int every sendEmail() invocation, including the ones that throw */
    public $sendEmailAttempts = 0;

    public function sendEmail($subject, $body, $target = null, $fromName = null, $attachments = [])
    {
        $this->sendEmailAttempts++;

        if ($this->sendEmailException) {
            throw $this->sendEmailException;
        }

        if ($this->sendEmailExceptionWithAttachments && !empty($attachments)) {
            throw $this->sendEmailExceptionWithAttachments;
        }

        $this->sendEmailCalls[] = ['subject' => $subject, 'body' => $body, 'target' => $target, 'fromName' => $fromName, 'attachments' => $attachments, 'user' => $this->currentUser];

        return true;
    }

    public function refundOrder($orderId, $refundToken, $amount, $reason = 'api')
    {
        if ($this->refundOrderException) {
            throw $this->refundOrderException;
        }

        $this->refundOrderCalls[] = [
            'orderId' => $orderId,
            'refundToken' => $refundToken,
            'amount' => $amount,
            'reason' => $reason,
        ];

        $this->orderStatus = $this->refundStatus;

        return [ 'id' => $orderId, 'status' => $this->refundStatus ];
    }

    public function getAccountLink($path, $parameters = [])
    {
        if ($this->accountLinkException) {
            throw $this->accountLinkException;
        }
        $this->accountLinkCalls[] = ['path' => $path, 'parameters' => $parameters];

        return 'https://accounts.example.test' . $path . '?' . http_build_query($parameters + ['authcode' => 'fake-login-token']);
    }

    /** @var array<string,int> address (lowercased) => accounts user id */
    public $accountsUsers = [];
    public $nextAccountsUserId = 90000;
    public $findOrCreateUserCalls = [];
    /** @var \Throwable|null thrown by findOrCreateUser() to simulate accounts failing */
    public $findOrCreateUserException = null;

    public function findOrCreateUser($email, $language = 'en', array $attributes = [])
    {
        if ($this->findOrCreateUserException) {
            throw $this->findOrCreateUserException;
        }

        $this->findOrCreateUserCalls[] = ['email' => $email, 'language' => $language] + ($attributes ? ['attributes' => $attributes] : []);

        $key = mb_strtolower($email);
        if (!isset($this->accountsUsers[$key])) {
            $this->accountsUsers[$key] = $this->nextAccountsUserId++;
        }
        return $this->accountsUsers[$key];
    }

    public $cancelOrderCalls = [];
    /** @var \Throwable|null thrown by cancelOrder() (e.g. a 409 while a payment is pending) */
    public $cancelOrderException = null;

    public function cancelOrder($orderId)
    {
        if ($this->cancelOrderException) {
            throw $this->cancelOrderException;
        }

        $this->cancelOrderCalls[] = $orderId;

        if ($this->orderStatus === 'PENDING') {
            $this->orderStatus = 'CANCELLED';
        }

        return [ 'id' => $orderId, 'status' => $this->orderStatus ];
    }
}
