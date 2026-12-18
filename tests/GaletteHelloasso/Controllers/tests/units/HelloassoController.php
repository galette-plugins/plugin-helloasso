<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteHelloasso\Controllers\tests\units;

use Galette\Core\AuthThrottle;
use Galette\Core\SecretBox;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Enums\PublicPageVisibility;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteHelloasso\Helloasso;
use GaletteHelloasso\HelloassoHistory;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * Helloasso controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class HelloassoController extends GaletteRoutingTestCase
{
    protected int $seed = 20260928061512;
    protected bool $load_plugins = true;

    /**
     * Requests sent to the (fake) HelloAsso API
     *
     * @var array<int, array<string, mixed>>
     */
    private array $api_calls = [];

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        //payment form is open to everyone, unless a test decides otherwise
        $this->setRawPreference('pref_bool_publicpages', value: true);
        $this->setRawPreference('pref_helloasso_publicpages_visibility_form', PublicPageVisibility::Everyone->value);
        //never reach HelloAsso: any call fails at once
        putenv('HTTPS_PROXY=http://127.0.0.1:1');
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        putenv('HTTPS_PROXY');
        unset($_SERVER['REMOTE_ADDR']);
        $this->login->logout();
        $this->container->get(AuthThrottle::class)->releaseAll();
        parent::tearDown();
    }

    /**
     * Set a secret, stored in core preferences
     *
     * @param string $name  Preference name
     * @param string $value Secret
     */
    private function setSecret(string $name, string $value): void
    {
        $this->assertTrue($this->preferences->setValue($name, $value, $this->login));
    }

    /**
     * Set a plugin preference
     *
     * @param string $name  Preference name
     * @param string $value Preference value
     */
    private function setHelloassoPref(string $name, string $value): void
    {
        $update = $this->zdb->update(HELLOASSO_PREFIX . Helloasso::TABLE);
        $update->set(['val_pref' => $value])->where(['nom_pref' => $name]);
        $this->zdb->execute($update);
    }

    /**
     * Configure plugin, as an administrator would
     */
    private function configure(): void
    {
        $this->setHelloassoPref('helloasso_organization_slug', 'galette-tests');
        $this->setHelloassoPref('helloasso_client_id', 'client-for-tests');
        $this->setSecret(Helloasso::PREF_CLIENT_SECRET, 'secret-for-tests');
    }

    /**
     * Answer HelloAsso API calls with given responses, in order
     *
     * Plugin settings must be set before: they are loaded here.
     *
     * @param array<int, array<string, mixed>> $responses JSON responses
     */
    private function fakeApi(array $responses): void
    {
        $this->api_calls = [];
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn(array $body) => new Response(200, ['Content-Type' => 'application/json'], (string)json_encode($body)),
            $responses
        )));
        $stack->push(Middleware::history($this->api_calls));
        $this->container->set(
            Helloasso::class,
            new Helloasso(
                zdb: $this->zdb,
                preferences: $this->preferences,
                routeparser: $this->routeparser,
                client: new Client(['handler' => $stack])
            )
        );
    }

    /**
     * Token response of the API
     *
     * @return array<string, mixed>
     */
    private function getTokenResponse(): array
    {
        return ['access_token' => 'access-for-tests', 'expires_in' => 1800, 'refresh_token' => 'refresh-for-tests'];
    }

    /**
     * Log in given member
     *
     * @param array<string,mixed> $mdata Member data
     */
    private function logMember(array $mdata): void
    {
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
    }

    /**
     * Set the amount of a contribution type
     *
     * @param int   $id_type Contribution type ID
     * @param float $amount  Amount
     */
    private function setTypeAmount(int $id_type, float $amount): void
    {
        $update = $this->zdb->update(ContributionsTypes::TABLE);
        $update->set(['amount' => $amount])->where([ContributionsTypes::PK => $id_type]);
        $this->zdb->execute($update);
    }

    /**
     * Post the payment form
     *
     * @param array<string, mixed> $data Posted data
     */
    private function postCheckout(array $data): ResponseInterface
    {
        $request = $this->createRequest('helloasso_formCheckout', [], 'POST')->withParsedBody($data);
        return $this->app->handle($request);
    }

    /**
     * Assert payment form has been refused with given message, before calling HelloAsso
     *
     * @param ResponseInterface $test_response Response
     * @param string            $message       Expected error message
     */
    private function expectCheckoutRefused(ResponseInterface $test_response, string $message): void
    {
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('helloasso_form')],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData(['error_detected' => [$message]]);
        //a call to HelloAsso would have logged an error
        $this->expectNoLogEntry();
    }

    /**
     * Only payment reasons proposed to the current user can be paid
     */
    public function testCheckoutRefusesUnproposedReason(): void
    {
        $this->configure();
        //type 1 (annual fee) is proposed, type 7 is inactive by default
        $this->setTypeAmount(1, 20);
        $this->setTypeAmount(7, 20);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '7', 'amount' => '1']),
            _T("You have to select an option.", "helloasso")
        );
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '1']),
            _T("You have to select an option.", "helloasso")
        );
        $this->expectCheckoutRefused(
            $this->postCheckout(['amount' => '20']),
            _T("You have to select an option.", "helloasso")
        );

        //membership fees are not proposed to visitors
        $this->login->logout();
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '1', 'amount' => '20']),
            _T("You have to select an option.", "helloasso")
        );
    }

    /**
     * Count payment form submissions from given address, as many times as given
     *
     * @param string $address Client address
     * @param int    $count   Submissions to count
     */
    private function countSubmissions(string $address, int $count): void
    {
        $throttle = $this->container->get(AuthThrottle::class);
        for ($i = 0; $i < $count; ++$i) {
            $throttle->recordEvent('helloasso-payment', $address, 120, 3600);
        }
    }

    /**
     * Assert payment form has been refused for too many submissions
     *
     * @param ResponseInterface $test_response Response
     */
    private function expectCheckoutThrottled(ResponseInterface $test_response): void
    {
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('helloasso_form')],
            $test_response->getHeader('Location')
        );
        $messages = $this->flash_data['slimFlash']['error_detected'] ?? [];
        $this->flash_data = [];
        $this->assertCount(1, $messages);
        $this->assertMatchesRegularExpression('/^Too many requests\. Please try again in \d+ seconds\.$/', $messages[0]);
        $this->expectNoLogEntry();
    }

    /**
     * Visitors cannot submit payment form endlessly
     */
    public function testCheckoutThrottlesVisitors(): void
    {
        $this->configure();
        $this->setTypeAmount(5, 10);
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';

        //one submission short of the limit: this one goes through, and is counted
        $this->countSubmissions('192.0.2.10', 119);
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "helloasso")
        );

        //the next one is refused before anything is checked
        $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));

        //another address is not held
        $_SERVER['REMOTE_ADDR'] = '192.0.2.11';
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "helloasso")
        );
    }

    /**
     * Logged in members are not held by the address they share with visitors
     */
    public function testCheckoutDoesNotThrottleMembers(): void
    {
        $this->configure();
        $this->setTypeAmount(5, 10);
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $this->countSubmissions('192.0.2.10', 120);
        $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));

        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "helloasso")
        );

        //a member displaying the form does not lift what is held against visitors
        $this->assertSame(200, $this->app->handle($this->createRequest('helloasso_form'))->getStatusCode());
        $this->expectNoLogEntry();
        $this->login->logout();
        $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));
    }

    /**
     * Visitors whose address cannot be determined are counted all together
     */
    public function testCheckoutThrottlesUnknownAddresses(): void
    {
        $this->configure();
        $this->setTypeAmount(5, 10);
        $this->logSuperAdmin();
        $this->preferences->setValue('pref_x_forwarded_for_index', 2, $this->login);
        $this->login->logout();

        try {
            //header is shorter than expected: request did not come through the proxies
            $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.20';
            $this->countSubmissions('unknown', 119);
            $this->expectCheckoutRefused(
                $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
                _T("You have to select an option.", "helloasso")
            );
            $_SERVER['HTTP_X_FORWARDED_FOR'] = 'not an address';
            $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));
        } finally {
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            $this->logSuperAdmin();
            $this->preferences->resetValue('pref_x_forwarded_for_index', $this->login);
        }
    }

    /**
     * Amount must be a number, at least the one of the payment reason
     */
    public function testCheckoutChecksAmount(): void
    {
        $this->configure();
        $this->setTypeAmount(5, 10);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        foreach (['', 'abc', '12abc', ['12']] as $amount) {
            $this->expectCheckoutRefused(
                $this->postCheckout(['item_id' => '5', 'amount' => $amount]),
                _T("Please enter an amount.", "helloasso")
            );
        }
        foreach (['9.99', '-20', '0'] as $amount) {
            $this->expectCheckoutRefused(
                $this->postCheckout(['item_id' => '5', 'amount' => $amount]),
                _T(
                    "The amount you've entered is lower than the minimum amount for the selected option. Please choose another option or change the amount.",
                    "helloasso"
                )
            );
        }

        //decimal comma is accepted: the checkout is requested, HelloAsso cannot be reached
        $test_response = $this->postCheckout(['item_id' => '5', 'amount' => '12,50']);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => [_T('An error occurred redirecting to the checkout form.', 'helloasso')]]);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Error while connecting to Helloasso');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Cannot create Helloasso checkout');
        $this->expectNoLogEntry();
    }

    /**
     * Payment form follows its visibility, displayed as well as submitted
     */
    public function testFormVisibility(): void
    {
        $name = 'pref_helloasso_publicpages_visibility_form';
        $this->setTypeAmount(5, 10);
        $this->configure();
        $this->setRawPreference(
            'pref_publicpages_visibility_generic',
            PublicPageVisibility::Everyone->value
        );

        foreach ([PublicPageVisibility::Hidden, PublicPageVisibility::StaffOnly] as $visibility) {
            $this->setRawPreference($name, $visibility->value);
            $responses = [
                $this->app->handle($this->createRequest('helloasso_form')),
                $this->postCheckout(['item_id' => '5', 'amount' => '10'])
            ];
            foreach ($responses as $test_response) {
                $this->assertSame(302, $test_response->getStatusCode());
                $this->assertSame([$this->routeparser->urlFor('slash')], $test_response->getHeader('Location'));
            }
            $this->expectFlashData(['error_detected' => [_T("Unauthorized"), _T("Unauthorized")]]);
        }
        $this->expectNoLogEntry();

        //its own visibility prevails over the default one
        $this->setRawPreference(
            'pref_publicpages_visibility_generic',
            PublicPageVisibility::Hidden->value
        );
        $this->setRawPreference($name, PublicPageVisibility::Everyone->value);
        $this->assertSame(200, $this->app->handle($this->createRequest('helloasso_form'))->getStatusCode());
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "helloasso")
        );
    }

    /**
     * Get the return page of a checkout
     *
     * @param array<string, string> $query Query parameters
     */
    private function getReturnPage(array $query): ResponseInterface
    {
        $request = $this->createRequest(
            route_name: 'helloasso_success',
            route_args: [],
            method: 'GET',
            content_type: 'text/html',
            query_params: $query
        );
        return $this->app->handle($request);
    }

    /**
     * Return page only displays checkouts started from the current session
     */
    public function testReturnPageOnlyShowsOwnCheckouts(): void
    {
        $this->configure();

        foreach ([['checkoutIntentId' => '42'], ['orderId' => '42'], ['code' => 'succeeded']] as $query) {
            $test_response = $this->getReturnPage($query);
            $this->assertSame(403, $test_response->getStatusCode());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'has not been started from this session');
            //HelloAsso has not been called
            $this->expectNoLogEntry();
        }

        //a checkout started from this session is looked for on HelloAsso
        $this->session->helloasso_checkouts = ['41', '42'];
        $test_response = $this->getReturnPage(['checkoutIntentId' => '42']);
        $this->assertSame(403, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Error while connecting to Helloasso');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'payment details could not be retrieved');
        $this->expectNoLogEntry();
    }

    /**
     * Get a plugin preference, as stored
     *
     * @param string $name Preference name
     */
    private function getHelloassoPref(string $name): string
    {
        $select = $this->zdb->select(HELLOASSO_PREFIX . Helloasso::TABLE);
        $select->where(['nom_pref' => $name]);
        return $this->zdb->execute($select)->current()->val_pref;
    }

    /**
     * Post preferences
     *
     * @param array<string, string> $data Posted data
     */
    private function postPreferences(array $data): void
    {
        $request = $this->createRequest('store_helloasso_preferences', [], 'POST')->withParsedBody(
            $data + ['helloasso_organization_slug' => 'galette-tests', 'helloasso_client_id' => 'client-for-tests']
        );
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => [_T('Helloasso settings have been saved.', 'helloasso')]]);
    }

    /**
     * Client secret is never sent back to the browser, and kept when left empty
     */
    public function testPreferencesSecret(): void
    {
        $this->configure();
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->createRequest('helloasso_preferences'));
        $this->assertSame(200, $test_response->getStatusCode());
        //organization cannot be retrieved from HelloAsso
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Error while connecting to Helloasso');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Exception when calling OrganisationApi');
        $this->expectNoLogEntry();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('client-for-tests', $body);
        $this->assertStringNotContainsString('secret-for-tests', $body);
        $this->assertMatchesRegularExpression('/<input\s+type="password"\s+name="helloasso_client_secret"/', $body);

        //empty secret keeps the stored one
        $this->postPreferences(['helloasso_client_secret' => ' ']);
        $this->assertSame('secret-for-tests', $this->preferences->getPluginValue(Helloasso::PREF_CLIENT_SECRET));

        $this->postPreferences(['helloasso_client_secret' => 'new-secret']);
        $this->assertSame('new-secret', $this->preferences->getPluginValue(Helloasso::PREF_CLIENT_SECRET));
        $this->expectNoLogEntry();
    }

    /**
     * A checkout is created on HelloAsso, and its details displayed on return
     */
    public function testCheckout(): void
    {
        $this->configure();
        $this->setTypeAmount(5, 10);
        $member = $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $this->fakeApi([
            $this->getTokenResponse(),
            ['id' => 1234, 'redirectUrl' => 'https://www.helloasso-sandbox.com/checkout/1234'],
            [
                'id' => 1234,
                'metadata' => ['item_id' => 5, 'item_name' => 'donation in money', 'member_id' => $member->id],
                'order' => [
                    'amount' => ['total' => 1250],
                    'date' => '2026-09-28T10:15:00+02:00',
                    'payments' => [['paymentMeans' => 'Card']]
                ]
            ]
        ]);

        $test_response = $this->postCheckout(['item_id' => '5', 'amount' => '12,50']);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(['https://www.helloasso-sandbox.com/checkout/1234'], $test_response->getHeader('Location'));
        $this->expectNoLogEntry();
        $this->assertSame(['1234'], $this->session->helloasso_checkouts);

        $this->assertCount(2, $this->api_calls);
        $checkout = json_decode((string)$this->api_calls[1]['request']->getBody(), associative: true);
        $this->assertSame(1250, $checkout['totalAmount']);
        $this->assertSame(['member_id' => $member->id, 'item_id' => 5, 'item_name' => 'donation in money'], $checkout['metadata']);

        //tokens are kept for next calls
        $select = $this->zdb->select(HELLOASSO_PREFIX . Helloasso::TABLE_TOKENS);
        $select->where(['type' => 'access_token']);
        $this->assertTrue(SecretBox::isSealed($this->zdb->execute($select)->current()->value));

        $test_response = $this->getReturnPage(['checkoutIntentId' => '1234', 'code' => 'succeeded']);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('donation in money', $body);
        $this->assertStringContainsString('Card', $body);
        $this->assertCount(3, $this->api_calls);
    }

    /**
     * Return page refuses to display unexpected checkout details
     */
    public function testReturnPageWithUnexpectedDetails(): void
    {
        $this->configure();
        $this->fakeApi([$this->getTokenResponse(), ['id' => 1234]]);
        $this->session->helloasso_checkouts = ['1234'];

        $test_response = $this->getReturnPage(['checkoutIntentId' => '1234']);
        $this->assertSame(403, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'payment details could not be retrieved');
        $this->expectNoLogEntry();
    }

    /**
     * Settings ask HelloAsso about the organization only once
     */
    public function testPreferencesOrganization(): void
    {
        $this->configure();
        $this->fakeApi([
            $this->getTokenResponse(),
            ['name' => 'Galette tests organization', 'type' => 'Association1901', 'category' => 'Other']
        ]);
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->createRequest('helloasso_preferences'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Galette tests organization', $body);
        $this->assertStringContainsString('Association1901', $body);
        $this->assertCount(2, $this->api_calls);
    }

    /**
     * Staff members choose payment reasons, but credentials stay for administrators
     */
    public function testPreferencesKeysPermission(): void
    {
        $this->configure();
        $this->fakeApi([
            $this->getTokenResponse(),
            ['name' => 'Galette tests organization', 'type' => 'Association1901', 'category' => 'Other']
        ]);

        $member_one = $this->getMemberOne();
        $staff_member = $this->getStaffMember($member_one);
        try {
            $this->logMember($this->dataAdherentOne());
            $this->assertTrue($this->login->isStaff());
            $this->assertFalse($this->login->isAdmin());

            $test_response = $this->app->handle($this->createRequest('helloasso_preferences'));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertStringNotContainsString('client-for-tests', (string)$test_response->getBody());

            $this->postPreferences([
                'helloasso_organization_slug' => 'staff-organization',
                'helloasso_client_id' => 'staff-client',
                'helloasso_client_secret' => 'staff-secret',
                'helloasso_test_mode' => '1'
            ]);
            $this->assertSame('galette-tests', $this->getHelloassoPref('helloasso_organization_slug'));
            $this->assertSame('client-for-tests', $this->getHelloassoPref('helloasso_client_id'));
            $this->assertSame('secret-for-tests', $this->preferences->getPluginValue(Helloasso::PREF_CLIENT_SECRET));
            $this->expectNoLogEntry();
        } finally {
            $this->login->logout();
            $this->resetStaffStatus($staff_member, $member_one);
        }
    }

    /**
     * Routes are read from the controller attributes
     */
    public function testRoutes(): void
    {
        foreach (
            [
                'helloasso_form' => '/plugins/helloasso/form',
                'helloasso_formCheckout' => '/plugins/helloasso/form',
                'helloasso_history' => '/plugins/helloasso/logs',
                'filter_helloasso_history' => '/plugins/helloasso/history/filter',
                'helloasso_preferences' => '/plugins/helloasso/preferences',
                'store_helloasso_preferences' => '/plugins/helloasso/preferences',
                'helloasso_webhook' => '/plugins/helloasso/webhook',
                'helloasso_success' => '/plugins/helloasso/success',
                'helloasso_back' => '/plugins/helloasso/back',
                'helloasso_error' => '/plugins/helloasso/error',
            ] as $name => $path
        ) {
            $this->assertStringEndsWith($path, $this->routeparser->urlFor($name), $name);
        }
        $this->assertStringEndsWith(
            '/plugins/helloasso/logs/page/2',
            $this->routeparser->urlFor('helloasso_history', ['option' => 'page', 'value' => '2'])
        );
    }

    /**
     * Checkout amount is rounded to the cent, not truncated
     */
    public function testCheckoutRoundsAmount(): void
    {
        $this->configure();
        $this->setTypeAmount(5, 10);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $this->fakeApi([
            $this->getTokenResponse(),
            ['id' => 1234, 'redirectUrl' => 'https://www.helloasso-sandbox.com/checkout/1234']
        ]);

        $this->assertSame(301, $this->postCheckout(['item_id' => '5', 'amount' => '19.99'])->getStatusCode());
        $this->expectNoLogEntry();
        $checkout = json_decode((string)$this->api_calls[1]['request']->getBody(), associative: true);
        $this->assertSame(1999, $checkout['totalAmount']);
        $this->assertSame(1999, $checkout['initialAmount']);
    }

    /**
     * Build a payment notification
     *
     * @param int $id_adh  Member ID
     * @param int $id_type Contribution type ID
     * @param int $amount  Amount, in cents
     *
     * @return array<string, mixed>
     */
    private function getPaymentNotification(int $id_adh, int $id_type, int $amount): array
    {
        return [
            'eventType' => 'Payment',
            'data' => [
                'id' => 98765,
                'amount' => $amount,
                'state' => 'Authorized',
                'cashOutState' => 'Transfered',
                'paymentMeans' => 'Card',
                'paymentReceiptUrl' => 'https://www.helloasso-sandbox.com/paiement/98765',
                'payer' => ['firstName' => 'Jane', 'lastName' => 'Doe']
            ],
            'metadata' => [
                'member_id' => $id_adh,
                'item_id' => $id_type,
                'item_name' => 'donation in money'
            ]
        ];
    }

    /**
     * Post a notification to the webhook, from HelloAsso address
     *
     * @param array<string, mixed> $notification Notification
     */
    private function postWebhook(array $notification): ResponseInterface
    {
        //HelloAsso production address
        $_SERVER['REMOTE_ADDR'] = '51.138.206.200';
        $sfactory = new \Slim\Psr7\Factory\StreamFactory();
        $request = $this->createRequest(
            route_name: 'helloasso_webhook',
            route_args: [],
            method: 'POST',
            content_type: 'application/json'
        )
            ->withBody($sfactory->createStream(json_encode($notification, JSON_THROW_ON_ERROR)));
        return $this->app->handle($request);
    }

    /**
     * Count contributions of a member
     *
     * @param int $id_adh Member ID
     */
    private function countContributions(int $id_adh): int
    {
        $select = $this->zdb->select(Contribution::TABLE);
        $select->where([\Galette\Entity\Adherent::PK => $id_adh]);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Get history entries, latest first
     *
     * @return array<int, \ArrayObject<string, mixed>>
     */
    private function getHistory(): array
    {
        $select = $this->zdb->select(HELLOASSO_PREFIX . HelloassoHistory::TABLE);
        $select->order(HelloassoHistory::PK . ' DESC');
        $entries = [];
        foreach ($this->zdb->execute($select) as $entry) {
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * Webhook stores the contribution once, even when notified again
     */
    public function testWebhook(): void
    {
        $member = $this->getMemberOne();

        $test_response = $this->postWebhook($this->getPaymentNotification($member->id, 5, 1250));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->assertSame(1, $this->countContributions($member->id));
        $history = $this->getHistory();
        $this->assertCount(1, $history);
        $this->assertSame(HelloassoHistory::STATE_PROCESSED, (int)$history[0]->state);
        $this->assertSame('DOE Jane', $history[0]->payer_name);
        //time is kept
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $history[0]->history_date);
        $this->assertEquals(12.5, $history[0]->amount);

        //notified again
        $test_response = $this->postWebhook($this->getPaymentNotification($member->id, 5, 1250));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'has already been processed');
        $this->expectNoLogEntry();
        $this->assertSame(1, $this->countContributions($member->id));
        $history = $this->getHistory();
        $this->assertCount(2, $history);
        $this->assertSame(HelloassoHistory::STATE_ALREADYDONE, (int)$history[0]->state);

        //from another address
        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
        $sfactory = new \Slim\Psr7\Factory\StreamFactory();
        $request = $this->createRequest(
            route_name: 'helloasso_webhook',
            route_args: [],
            method: 'POST',
            content_type: 'application/json'
        )
            ->withBody($sfactory->createStream(json_encode($this->getPaymentNotification($member->id, 5, 1250))));
        $this->assertSame(403, $this->app->handle($request)->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unauthorized Helloasso notification');
        $this->expectNoLogEntry();
        $this->assertCount(2, $this->getHistory());
    }

    /**
     * No contribution is stored when the payment cannot be added to history
     */
    public function testWebhookHistoryFailure(): void
    {
        $member = $this->getMemberOne();
        $notification = $this->getPaymentNotification($member->id, 5, 1250);
        //too long for its column
        $notification['data']['payer']['lastName'] = str_repeat('Doe', 100);

        //on PostgreSQL, an error aborts the whole test transaction
        $savepoint = $this->zdb->isPostgres();
        if ($savepoint) {
            $this->zdb->db->query('SAVEPOINT history_failure', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        }
        $test_response = $this->postWebhook($notification);
        if ($savepoint) {
            $this->zdb->db->query('ROLLBACK TO SAVEPOINT history_failure', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        }

        $this->assertSame(500, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred trying to add log entry.');
        $this->expectNoLogEntry();
        $this->assertCount(0, $this->getHistory());
        $this->assertSame(0, $this->countContributions($member->id));
    }

    /**
     * History lists stored payments
     */
    public function testHistory(): void
    {
        $member = $this->getMemberOne();
        $this->assertSame(200, $this->postWebhook($this->getPaymentNotification($member->id, 5, 1250))->getStatusCode());
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->createRequest('helloasso_history'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('98765', $body);
        $this->assertStringContainsString('DOE Jane', $body);
        $this->assertStringContainsString(mb_strtoupper($member->name) . ' ' . $member->surname, $body);
    }
}
