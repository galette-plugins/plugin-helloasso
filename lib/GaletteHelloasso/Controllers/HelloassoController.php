<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteHelloasso\Controllers;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Controllers\AbstractPluginController;
use Galette\Controllers\Attributes\Route;
use Galette\Core\AuthThrottle;
use Galette\Core\History;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\PaymentType;
use Galette\Middleware\PublicPages;
use GaletteHelloasso\Helloasso;
use GaletteHelloasso\HelloassoHistory;
use GaletteHelloasso\Filters\HelloassoHistoryList;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Throwable;

/**
 * Galette Helloasso plugin controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @author Guillaume AGNIERAY <dev@agnieray.net>
 */

class HelloassoController extends AbstractPluginController
{
    /**
     * @var array<string, mixed>
     */
    #[Inject("Plugin Galette Helloasso")]
    protected array $module_info;

    #[Inject]
    protected Helloasso $helloasso;

    private const string THROTTLE_SCOPE = 'helloasso-payment';

    /**
     * Main form
     */
    #[Route(
        name: 'helloasso_form',
        pattern: '/form',
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function form(Response $response): Response
    {
        $helloasso = $this->helloasso;

        $current_url = $this->preferences->getURL();

        $params = [
            'helloasso'     => $helloasso,
            'amounts'       => $helloasso->getAmounts($this->login),
            'page_title'    => _T('HelloAsso payment', 'helloasso'),
            'message'       => null,
            'current_url'   => rtrim($current_url, '/'),
            'module_id'     => $this->getModuleId()
        ];

        if (!$helloasso->isLoaded()) {
            $this->flash->addMessageNow(
                'error',
                _T("<strong>Payment could not work</strong>: An error occurred (that has been logged) while loading Helloasso settings from the database.<br/>Please report the issue to the staff.", "helloasso")
                . '<br/>' . _T("Our apologies for the annoyance.", "helloasso")
            );
        }

        if ($helloasso->getOrganizationSlug() == null || $helloasso->getClientId() == null || $helloasso->getClientSecret() == null) {
            $this->flash->addMessageNow(
                'error',
                _T("Helloasso details have not been defined. Please ask an administrator to add them in the plugin's settings.", "helloasso")
            );
        }

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('helloasso_form'),
            $params
        );
        return $response;
    }

    /**
     * Throttle public form submissions
     *
     * @return int Seconds to wait before submitting again, 0 if the submission is accepted
     */
    private function throttleCheckout(AuthThrottle $throttle): int
    {
        $address = $this->helloasso->getUserIPAddress();
        if ($this->login->isLogged() || $address === '') {
            return 0;
        }

        // Asked before anything is done, so that a caller being refused costs
        // nothing but a lookup
        $delay = $throttle->getDelayForEvent(self::THROTTLE_SCOPE, $address);
        if ($delay > 0) {
            return $delay;
        }

        // The attempt is counted, not its outcome: what is limited is how many
        // times the form can be submitted, whatever it answers
        $throttle->recordEvent(
            scope: self::THROTTLE_SCOPE,
            identifier: $address,
            attempts: 120,
            window: 3600
        );
        return 0;
    }

    /**
     * Checkout form
     */
    #[Route(
        name: 'helloasso_formCheckout',
        pattern: '/form',
        methods: 'POST',
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function formCheckout(Request $request, Response $response, AuthThrottle $throttle): Response
    {
        $helloasso_request = $request->getParsedBody();
        $helloasso = $this->helloasso;

        $delay = $this->throttleCheckout($throttle);
        if ($delay > 0) {
            $this->flash->addMessage(
                'error_detected',
                sprintf(
                    //TRANS: %1$d is the number of seconds to wait
                    _T('Too many requests. Please try again in %1$d seconds.', 'helloasso'),
                    $delay
                )
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('helloasso_form'));
        }

        // Only reasons proposed to the current user can be paid
        $item_id = (int)($helloasso_request['item_id'] ?? 0);
        $helloasso_amounts = $helloasso->getAmounts($this->login);
        if (!isset($helloasso_amounts[$item_id])) {
            $this->flash->addMessage(
                'error_detected',
                _T("You have to select an option.", "helloasso")
            );

            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('helloasso_form'));
        }
        $contribution_type = new ContributionsTypes($this->zdb, $item_id);

        // Check the amount, accepting a decimal comma
        $amount = $helloasso_request['amount'] ?? '';
        $amount = is_string($amount) ? str_replace(',', '.', trim($amount)) : '';
        if (!is_numeric($amount)) {
            $this->flash->addMessage(
                'error_detected',
                _T("Please enter an amount.", "helloasso")
            );

            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('helloasso_form'));
        }
        $amount_check = $helloasso_amounts[$item_id]['amount'];

        if ((float)$amount < (float)$amount_check) {
            $this->flash->addMessage(
                'error_detected',
                _T("The amount you've entered is lower than the minimum amount for the selected option. Please choose another option or change the amount.", "helloasso")
            );

            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('helloasso_form'));
        } else {
            $metadata = [];

            if ($this->login->isLogged() && !$this->login->isSuperAdmin()) {
                $metadata['member_id'] = $this->login->id;
            }

            $metadata['item_id'] = $item_id;
            $metadata['item_name'] = $helloasso_amounts[$item_id]['name'];

            $contains_donation = !$contribution_type->isExtension();

            $checkout = $helloasso->checkout($metadata, (float)$amount * 100, $contains_donation);

            if (!$checkout) {
                $this->flash->addMessage(
                    'error_detected',
                    _T('An error occurred redirecting to the checkout form.', 'helloasso')
                );

                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('helloasso_form'));
            } else {
                //the return page will only display checkouts started here
                if (isset($checkout['id'])) {
                    $checkouts = $this->session->helloasso_checkouts ?? [];
                    $checkouts[] = (string)$checkout['id'];
                    $this->session->helloasso_checkouts = array_slice($checkouts, -10);
                }

                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $checkout['redirectUrl']);
            }
        }
    }

    /**
     * Logs page
     *
     * @param string|null     $option Either order, reset or page
     * @param string|int|null $value  Option value
     */
    #[Route(name: 'helloasso_history', pattern: '/logs[/{option:order|reset|page}/{value}]')]
    public function logs(
        Request $request,
        Response $response,
        ?string $option = null,
        string|int|null $value = null
    ): Response {
        $helloasso_history = new HelloassoHistory($this->zdb, $this->login, $this->preferences);
        $helloasso = $this->helloasso;

        $filters = [];
        if (isset($this->session->filter_helloasso_history)) {
            $filters = $this->session->filter_helloasso_history;
        } else {
            $filters = new HelloassoHistoryList($this->preferences);
        }

        if (isset($request->getQueryParams()['nbshow'])) {
            $filters->show = $request->getQueryParams()['nbshow'];
        }

        if ($option !== null) {
            switch ($option) {
                case 'page':
                    $filters->current_page = (int)$value;
                    break;
                case 'order':
                    $filters->orderby = $value;
                    break;
                default:
                    break;
            }
        }

        $this->session->filter_helloasso_history = $filters;

        $helloasso_history->setFilters($filters);
        $logs = $helloasso_history->getHelloassoHistory();
        $logs_count = $helloasso_history->getCount();

        //assign pagination variables to the template and add pagination links
        $filters->setViewPagination($this->routeparser, $this->view);

        $params = [
            'page_title'        => _T("Helloasso History", "helloasso"),
            'helloasso_history' => $helloasso_history,
            'helloasso'         => $helloasso,
            'logs'              => $logs,
            'nb'                => $logs_count,
            'module_id'         => $this->getModuleId()
        ];

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('helloasso_history'),
            $params
        );
        return $response;
    }

    /**
     * Filter
     */
    #[Route(name: 'filter_helloasso_history', pattern: '/history/filter', methods: 'POST')]
    public function filter(Request $request, Response $response): Response
    {
        $post = $request->getParsedBody();

        $filters = $this->session->filter_helloasso_history ?? new HelloassoHistoryList($this->preferences);

        if (isset($post['clear_filter'])) {
            $filters->reinit();
        } else {
            if (isset($post['nbshow']) && is_numeric($post['nbshow'])) {
                $filters->show = (int)$post['nbshow'];
            }

            if (isset($post['end_date_filter']) || isset($post['start_date_filter'])) {
                if (isset($post['start_date_filter'])) {
                    $filters->start_date_filter = $post['start_date_filter'];
                }
                if (isset($post['end_date_filter'])) {
                    $filters->end_date_filter = $post['end_date_filter'];
                }
            }

            if (isset($post['payment_filter'])) {
                $filters->payment_filter = $post['payment_filter'];
            }

            if (isset($post['payer_filter'])) {
                $filters->payer_filter = $post['payer_filter'];
            }

            if (isset($post['reason_filter'])) {
                $filters->reason_filter = $post['reason_filter'];
            }

            if (isset($post['method_filter'])) {
                $filters->method_filter = $post['method_filter'];
            }
        }

        $this->session->filter_helloasso_history = $filters;

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('helloasso_history'));
    }

    /**
     * Preferences
     */
    #[Route(name: 'helloasso_preferences', pattern: '/preferences')]
    public function preferences(Request $request, Response $response): Response
    {
        $helloasso = $this->helloasso;
        $kept = $this->pullFormValues('helloasso_preferences');
        if ($kept !== null) {
            $this->setPreferences($helloasso, $kept);
        }

        $amounts = $helloasso->getAllAmounts();
        $tab = $request->getQueryParams()['tab'] ?? 'helloasso';

        $params = [
            'page_title'    => _T('Helloasso Settings', 'helloasso'),
            'helloasso'     => $helloasso,
            'webhook_url'   => $this->preferences->getURL() . $this->routeparser->urlFor('helloasso_webhook'),
            'amounts'       => $amounts,
            'tab'           => $tab,
            //one call to HelloAsso for the whole page
            'organization'  => $helloasso->getOrganization(),
            'documentation' => 'https://galette-plugins.github.io/plugin-helloasso/' . ($this->i18n->getAbbrev() !== 'en' ? $this->i18n->getAbbrev() : '') . '#preferences'
        ];

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('helloasso_preferences'),
            $params
        );
        return $response;
    }

    /**
     * Store Preferences
     */
    #[Route(name: 'store_helloasso_preferences', pattern: '/preferences', methods: 'POST')]
    public function storePreferences(Request $request, Response $response): Response
    {
        $post = $request->getParsedBody();
        $helloasso = $this->helloasso;

        $this->setPreferences($helloasso, $post);

        $stored = $helloasso->store($this->login);
        if ($stored) {
            $this->flash->addMessage(
                'success_detected',
                _T('Helloasso settings have been saved.', 'helloasso')
            );
        } else {
            //secret is never displayed again
            unset($post['helloasso_client_secret']);
            $this->keepFormValues('helloasso_preferences', $post);
            $this->flash->addMessage(
                'error_detected',
                _T('An error occurred saving helloasso settings.', 'helloasso')
            );
            //tells why the secret was refused, a missing encryption key for instance
            foreach ($this->preferences->getErrors() as $error) {
                $this->flash->addMessage('error_detected', $error);
            }
        }

        if (isset($post['tab']) && $post['tab'] != 'helloasso') {
            $tab = '?tab=' . $post['tab'];
        } else {
            $tab = '';
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('helloasso_preferences') . $tab);
    }

    /**
     * Set settings from posted values
     *
     * @param Helloasso            $helloasso HelloAsso settings
     * @param array<string, mixed> $post      Posted values
     */
    private function setPreferences(Helloasso $helloasso, array $post): void
    {
        if ($this->accessControl->can('helloasso:keys')) {
            $helloasso->setTestMode(enabled: array_key_exists('helloasso_test_mode', $post));
            $helloasso->setSepaOption(enabled: array_key_exists('helloasso_sepa_option', $post));
            if (isset($post['helloasso_organization_slug'])) {
                $helloasso->setOrganizationSlug($post['helloasso_organization_slug']);
            }
            if (isset($post['helloasso_client_id'])) {
                $helloasso->setClientId($post['helloasso_client_id']);
            }
            //secret is never displayed, an empty value keeps the current one
            if (isset($post['helloasso_client_secret']) && trim($post['helloasso_client_secret']) !== '') {
                $helloasso->setClientSecret(trim($post['helloasso_client_secret']));
            }
        }
        if (isset($post['inactives'])) {
            $helloasso->setInactives($post['inactives']);
        } else {
            $helloasso->unsetInactives();
        }
    }

    /**
     * Webhook
     */
    #[Route(name: 'helloasso_webhook', pattern: '/webhook', methods: 'POST', requiresAuth: false)]
    public function webhook(Request $request, Response $response): Response
    {
        $body = $request->getBody();
        $post = json_decode($body->getContents(), associative: true);
        $helloasso = $this->helloasso;

        // Verify notification authenticity
        // https://dev.helloasso.com/docs/secure-webhook
        $legit_ip_address = $helloasso->getTestMode() ? '4.233.135.234' : '51.138.206.200';
        //the preferences say how many proxies sit in front, if any; without
        //them an instance behind one would see its proxy address here
        $notification_ip_address = History::findUserIPAddress($this->preferences);
        if ($notification_ip_address != $legit_ip_address) {
            Analog::log(
                'Unauthorized Helloasso notification detected!',
                Analog::ERROR
            );
            return $response->withStatus(403);
        }

        Analog::log(
            "Helloasso webhook request: " . var_export($post, return: true),
            Analog::DEBUG
        );

        if (
            isset($post['eventType'], $post['data']['state'], $post['data']['cashOutState'], $post['metadata']['item_id'])
            && $post['eventType'] == 'Payment'
            && $post['data']['state'] == 'Authorized'
            && $post['data']['cashOutState'] == 'Transfered'
            && $post['metadata']['item_id']
        ) {
            $hh = new HelloassoHistory($this->zdb, $this->login, $this->preferences);
            if (!$hh->add($post)) {
                //HelloAsso will send it again
                return $response->withStatus(500, 'Internal error');
            }

            // are we working on a real contribution?
            $real_contrib = false;
            if (array_key_exists('member_id', $post['metadata'])) {
                $real_contrib = true;
            }

            if ($hh->isProcessed($post)) {
                Analog::log(
                    'A Helloasso payment notification has been received, but it has already been processed!',
                    Analog::WARNING
                );
                $hh->setState(HelloassoHistory::STATE_ALREADYDONE);
            } else {
                /**
                 * Let's add the relevant contribution.
                 * We will use the following parameters:
                 * - $post['data']['amount']: the amount
                 * - $post['metadata']['member_id']: member id
                 * - $post['metadata']['item_id']: contribution type id
                 *
                 * If no member id is provided, we only send to post contribution
                 * script, Galette does not handle anonymous contributions
                 */
                $amount = $post['data']['amount'];
                $member_id = array_key_exists('member_id', $post['metadata']) ? $post['metadata']['member_id'] : '';
                $contrib_args = [
                    'type'          => $post['metadata']['item_id'],
                    'adh'           => $member_id,
                    'payment_type'  => PaymentType::HELLOASSO
                ];
                $check_contrib_args = [
                    ContributionsTypes::PK  => $post['metadata']['item_id'],
                    Adherent::PK            => $member_id,
                    'type_paiement_cotis'   => PaymentType::HELLOASSO,
                    'montant_cotis'         => $amount / 100,
                ];
                if ($this->preferences->pref_membership_ext != '') {
                    $contrib_args['ext'] = $this->preferences->pref_membership_ext;
                }
                $contrib = $this->factory->make(Contribution::class, ['args' => $contrib_args]);

                // all goes well, we can proceed
                if ($real_contrib) {
                    // Check contribution to set $contrib->errors to [] and handle contribution overlap
                    $valid = $contrib->setNoCheckLogin()->check($check_contrib_args, [], []);
                    if ($valid !== true) {
                        Analog::log(
                            'Checking values before storing a new contribution from a Helloasso payment failed:'
                            . implode("\n   ", $valid),
                            Analog::ERROR
                        );
                        $hh->setState(HelloassoHistory::STATE_ERROR);
                        return $response->withStatus(500, 'Internal error');
                    }

                    if ($contrib->store()) {
                        // contribution has been stored :)
                        Analog::log(
                            'A Helloasso payment has been successfully stored as a contribution',
                            Analog::DEBUG
                        );
                        $hh->setState(HelloassoHistory::STATE_PROCESSED);
                    } else {
                        // something went wrong :'(
                        Analog::log(
                            'An error occurred while storing a new contribution from a Helloasso payment',
                            Analog::ERROR
                        );
                        $hh->setState(HelloassoHistory::STATE_ERROR);
                        return $response->withStatus(500, 'Internal error');
                    }
                    return $response->withStatus(200);
                } else {
                    Analog::log(
                        'A Helloasso payment has been successfully stored as a public donation',
                        Analog::DEBUG
                    );
                    $hh->setState(HelloassoHistory::STATE_PUBLIC);
                }
            }
            return $response->withStatus(200);
        } else {
            // Ignore all other helloasso events.
            Analog::log(
                'Helloasso event ignored. Only Authorized Payments events are processed.',
                Analog::DEBUG
            );
            return $response->withStatus(200);
        }
    }

    /**
     * Return URL
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(name: 'helloasso_success', pattern: '/success', requiresAuth: false)]
    public function returnUrl(Request $request, Response $response): Response
    {
        $query_params = $request->getQueryParams();
        $checkout_id = $query_params['checkoutIntentId'] ?? null;
        $order_id = $query_params['orderId'] ?? null;
        $code = $query_params['code'] ?? null;
        $details = [];

        if (!$checkout_id && !$order_id && !$code) {
            throw new HttpNotFoundException($request);
        }

        if (!in_array((string)$checkout_id, $this->session->helloasso_checkouts ?? [], strict: true)) {
            Analog::log(
                'HelloAsso checkout #' . $checkout_id . ' has not been started from this session, its details are not displayed.',
                Analog::WARNING
            );
            throw new HttpForbiddenException($request);
        }

        try {
            $helloasso = $this->helloasso;
            $tokens = $helloasso->getTokens();

            $client = $helloasso->setupClient();
            $headers = [
                'headers' => [
                    'accept' => 'application/json',
                    'authorization' => 'Bearer ' . $tokens['access_token']
                ]
            ];

            $api_response = $client->request(
                'GET',
                $helloasso->getApiRoute()
                . 'v5/organizations/'
                . $helloasso->getOrganizationSlug()
                . '/checkout-intents/'
                . $checkout_id,
                $headers
            );
            $checkout = json_decode($api_response->getBody()->getContents(), associative: true);

            $details = [
                'amount' => $checkout['order']['amount']['total'] / 100,
                'date' => $checkout['order']['date'],
                'method' => $checkout['order']['payments'][0]['paymentMeans'],
                'reason' => $checkout['metadata']['item_name']
            ];

            $params = [
                'page_title' => _T('HelloAsso payment done', 'helloasso'),
                'details' => $details
            ];

            // display page
            $this->view->render(
                $response,
                $this->getTemplate('helloasso_success'),
                $params
            );
            return $response;
        } catch (Throwable $e) {
            Analog::log(
                'HelloAsso payment details could not be retrieved and displayed on the confirmation page: '
                . $e->getMessage(),
                Analog::WARNING
            );
            throw new HttpForbiddenException($request);
        }
    }

    /**
     * Back URL
     */
    #[Route(name: 'helloasso_back', pattern: '/back', requiresAuth: false)]
    public function backUrl(Response $response): Response
    {
        $this->flash->addMessage(
            'info_detected',
            _T('You are back here after clicking a return link from a HelloAsso page. You can proceed with a new payment if you wish.', 'helloasso')
        );
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('helloasso_form'));
    }

    /**
     * Error URL
     */
    #[Route(name: 'helloasso_error', pattern: '/error', requiresAuth: false)]
    public function errorUrl(Request $request, Response $response): Response
    {
        $helloasso_request = $request->getQueryParams();

        $params = [
            'page_title'    => _T('Helloasso payment failure', 'helloasso'),
            'error'         => $helloasso_request
        ];

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('helloasso_error'),
            $params
        );
        return $response;
    }
}
