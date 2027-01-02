<?php

declare(strict_types=1);

/*
 * This file is a part of the Civilizationbot project.
 *
 * Copyright (c) 2021-present Valithor Obsidion <valithor@civ13.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Discord;

use Civ13\Civ13;
use Civ13\ServerDirectory\SystemDns;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Browser;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

use function React\Async\await;
use function React\Promise\all;
use function React\Promise\resolve;

class DiscordWebAuth
{
    protected array $sessions;
    protected array $params;
    protected string $CLIENT_ID = '';
    protected string $CLIENT_SECRET = '';
    protected string $requesting_ip;

    protected string $baseURL = 'https://discord.com/api/v10';
    protected string $default_redirect;

    protected string|false $access_token = false;
    protected string $state = '';
    public ?object $user = null;
    public ?array $connections = null;

    protected string $external_ip = '';
    protected string $web_address = 'www.civ13.com:55555/';
    protected string $redirect_home = '';
    protected ?string $originating_url = null;
    /** @var list<string> Exact URLs as registered in Discord OAuth2 settings. */
    protected array $allowed_uri = [];

    private Browser $browser;
    private ?LoggerInterface $logger;

    /**
     * @param Civ13                  $civ13         The bot instance (used for logger/browser/loop).
     * @param array<string, mixed>   &$sessions     The shared per-IP session store (held by reference).
     * @param string                 $client_id     Discord application client id.
     * @param string                 $client_secret Discord application client secret.
     * @param string                 $web_address   Public host for building redirect URIs.
     * @param int                    $http_port     Public HTTP port.
     * @param string                 $resolved_ip   Resolved server IP, added to the allowed redirect list.
     * @param ServerRequestInterface $request       The incoming OAuth2 callback request.
     * @param ?Browser               $browser       Optional non-blocking HTTP client.
     */
    public function __construct(
        Civ13 $civ13,
        array &$sessions,
        string $client_id,
        string $client_secret,
        string $web_address,
        int $http_port,
        string $resolved_ip,
        ServerRequestInterface $request,
        ?Browser $browser = null,
    ) {
        $this->sessions = &$sessions;
        $this->CLIENT_ID = $client_id;
        $this->CLIENT_SECRET = $client_secret;
        $this->params = $request->getQueryParams();
        $this->requesting_ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $this->logger = $civ13->logger ?? null;
        $this->browser = $browser ?? ($civ13->browser ?? (isset($civ13->loop) ? SystemDns::browser($civ13->loop) : new Browser()));

        $this->web_address = "$web_address:$http_port";
        $this->redirect_home = "http://{$this->web_address}/";
        $this->allowed_uri[] = "{$this->redirect_home}dwa";
        if ($resolved_ip !== '') {
            $this->allowed_uri[] = "http://{$resolved_ip}:$http_port/dwa";
        }

        $this->default_redirect = $request->getUri()->getScheme().'://'.$request->getUri()->getHost().':'.$http_port.explode('?', $request->getUri()->getPath())[0];
        $referer = $request->getHeaderLine('referer');
        $this->originating_url = $referer !== '' ? $referer : $request->getUri()->getScheme().'://'.$request->getUri()->getHost();

        if (isset($this->sessions[$this->requesting_ip]['discord_state'])) {
            $this->state = (string) $this->sessions[$this->requesting_ip]['discord_state'];
        } else {
            // Cryptographically random OAuth2 CSRF token.
            $this->state = bin2hex(random_bytes(16));
            $this->sessions[$this->requesting_ip]['discord_state'] = $this->state;
        }

        if (isset($this->sessions[$this->requesting_ip]['discord_access_token'])) {
            $this->access_token = (string) $this->sessions[$this->requesting_ip]['discord_access_token'];
        }
    }

    /**
     * Populates `$this->user` and `$this->connections` asynchronously when a session token is present.
     *
     * @return PromiseInterface<self>
     */
    public function hydrateSessionAsync(): PromiseInterface
    {
        if (! $this->access_token) {
            return resolve($this);
        }

        return all([
            $this->getUserAsync(),
            $this->getConnectionsAsync(),
        ])->then(function (array $results): self {
            $this->user = $results[0];
            $this->connections = $results[1];

            return $this;
        });
    }

    /**
     * Performs a non-blocking HTTP request to the Discord API via React\Http\Browser.
     *
     * @return PromiseInterface<mixed>
     */
    public function apiRequestAsync(string $url = '', object|array|null $post = null, ?bool $associative = null): PromiseInterface
    {
        if ($url === '') {
            return resolve(null);
        }

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'Civ13',
        ];
        if ($this->access_token) {
            $headers['Authorization'] = 'Bearer '.$this->access_token;
        }

        $client = $this->browser->withTimeout(15.0)->withRejectErrorResponse(false);

        if ($post !== null) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $promise = $client->post($url, $headers, http_build_query((array) $post));
        } else {
            $promise = $client->get($url, $headers);
        }

        return $promise->then(
            static function (ResponseInterface $response) use ($associative): mixed {
                $body = (string) $response->getBody();
                if ($body === '') {
                    return null;
                }

                return json_decode($body, $associative);
            },
            static fn (): null => null
        );
    }

    /** Redirects the browser to the Discord OAuth2 authorize page, or to the first allowed URI when the redirect target is not whitelisted. */
    public function login(?string $redirect_uri = null, ?string $scope = 'identify guilds connections'): Response
    {
        $target = $redirect_uri ?: $this->default_redirect;
        if (! in_array($target, $this->allowed_uri, true)) {
            $this->logger?->info('[DWA] Redirect URI not allowed: '.$target.' => '.$this->allowed_uri[0]);

            return new Response(
                Response::STATUS_FOUND,
                ['Location' => $this->allowed_uri[0].'?login']
            );
        }

        $params = [
            'client_id' => $this->CLIENT_ID,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $this->state,
            'redirect_uri' => $target,
        ];

        return new Response(
            Response::STATUS_FOUND,
            ['Location' => ($this->baseURL.'/oauth2/authorize?'.http_build_query($params))]
        );
    }

    /** Clears this IP's session and redirects home. */
    public function logout(): Response
    {
        unset($this->sessions[$this->requesting_ip]);

        return new Response(
            Response::STATUS_FOUND,
            ['Location' => ($this->redirect_home ?: $this->default_redirect)]
        );
    }

    /**
     * Exchanges the OAuth2 `code` for an access token asynchronously (when `$state` matches) and redirects home.
     *
     * @return PromiseInterface<Response>
     */
    public function getTokenAsync(string $state = '', string $redirect_uri = ''): PromiseInterface
    {
        $code = (string) ($this->params['code'] ?? '');

        if ($state === '' || $code === '' || $this->state === '' || ! hash_equals($this->state, $state)) {
            return resolve(new Response(Response::STATUS_BAD_REQUEST));
        }

        // Single-use: burn the state so a replayed callback cannot reuse it.
        unset($this->sessions[$this->requesting_ip]['discord_state']);
        $this->state = '';

        $params = [
            'client_id' => $this->CLIENT_ID,
            'client_secret' => $this->CLIENT_SECRET,
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => ($redirect_uri ?: $this->default_redirect),
        ];

        return $this->apiRequestAsync($this->baseURL.'/oauth2/token', $params)->then(
            function (mixed $token): Response {
                if (is_object($token) && ! isset($token->error) && isset($token->access_token)) {
                    $this->sessions[$this->requesting_ip]['discord_access_token'] = $token->access_token;
                }

                return new Response(
                    Response::STATUS_FOUND,
                    ['Location' => ($this->redirect_home ?: $this->default_redirect)]
                );
            }
        );
    }

    public function getToken(string $state = '', string $redirect_uri = ''): Response
    {
        if (\Fiber::getCurrent() === null) {
            throw new \LogicException('DiscordWebAuth::getToken() requires an active Fiber; call getTokenAsync() instead.');
        }

        return await($this->getTokenAsync($state, $redirect_uri));
    }

    /**
     * Revokes the current access token with Discord asynchronously and logs the user out.
     *
     * @return PromiseInterface<Response>
     */
    public function removeTokenAsync(): PromiseInterface
    {
        if (! $this->access_token) {
            return resolve($this->logout());
        }

        $params = [
            'client_id' => $this->CLIENT_ID,
            'client_secret' => $this->CLIENT_SECRET,
            'access_token' => $this->access_token,
        ];

        return $this->apiRequestAsync($this->baseURL.'/oauth2/token/remove', $params)->then(
            fn (): Response => $this->logout()
        );
    }

    public function removeToken(): Response
    {
        if (\Fiber::getCurrent() === null) {
            throw new \LogicException('DiscordWebAuth::removeToken() requires an active Fiber; call removeTokenAsync() instead.');
        }

        return await($this->removeTokenAsync());
    }

    /**
     * Fetches `/users/@me` plus the user's guilds asynchronously, decorating them with avatar/icon CDN URLs.
     *
     * @return PromiseInterface<?object>
     */
    public function getUserAsync(): PromiseInterface
    {
        return $this->apiRequestAsync($this->baseURL.'/users/@me')->then(
            function (mixed $user): PromiseInterface {
                if (! is_object($user) || ! isset($user->id)) {
                    return resolve(null);
                }

                $user->avatar_url = 'https://cdn.discordapp.com/avatars/'.$user->id.'/'.($user->avatar ?? '').'.png';

                return $this->apiRequestAsync($this->baseURL.'/users/@me/guilds')->then(
                    static function (mixed $guilds) use ($user): object {
                        $user->guilds = $guilds;
                        foreach ((is_iterable($user->guilds) ? $user->guilds : []) as $key => $guild) {
                            if (isset($guild->icon) && $guild->icon) {
                                $user->guilds[$key]->avatar_url = 'https://cdn.discordapp.com/icons/'.$guild->id.'/'.$guild->icon.'.png';
                            }
                        }

                        return $user;
                    }
                );
            }
        );
    }

    public function getUser(): ?object
    {
        if (\Fiber::getCurrent() === null) {
            throw new \LogicException('DiscordWebAuth::getUser() requires an active Fiber; call getUserAsync() instead.');
        }

        return await($this->getUserAsync());
    }

    /**
     * Fetches `/users/@me/connections` asynchronously and mirrors each connection's id/name into the session.
     *
     * @return PromiseInterface<?array>
     */
    public function getConnectionsAsync(): PromiseInterface
    {
        return $this->apiRequestAsync($this->baseURL.'/users/@me/connections')->then(
            function (mixed $connections): ?array {
                if (! is_array($connections)) {
                    return null;
                }

                foreach ($connections as $connection) {
                    if (is_object($connection) && isset($connection->type)) {
                        $this->sessions[$this->requesting_ip]['oauth_'.$connection->type.'_id'] = $connection->id;
                        $this->sessions[$this->requesting_ip]['oauth_'.$connection->type.'_name'] = $connection->name;
                        if ($connection->type === 'steam') {
                            $this->sessions[$this->requesting_ip]['oauth_steam_url'] = "https://steamcommunity.com/profiles/{$connection->id}/";
                        }
                    }
                }

                return $connections;
            }
        );
    }

    public function getConnections(): ?array
    {
        if (\Fiber::getCurrent() === null) {
            throw new \LogicException('DiscordWebAuth::getConnections() requires an active Fiber; call getConnectionsAsync() instead.');
        }

        return await($this->getConnectionsAsync());
    }

    /** Whether a Discord user has been resolved for this session. */
    public function isAuthed(): bool
    {
        return ! is_null($this->user);
    }

    /** The authed user's guild matching `$id`, or false when unauthenticated or not a member. */
    public function getGuild(string|int $id): mixed
    {
        if (is_null($this->user)) {
            return false;
        }

        foreach ($this->user->guilds ?? [] as $guild) {
            if ($guild->id == $id) {
                return $guild;
            }
        }

        return false;
    }
}
