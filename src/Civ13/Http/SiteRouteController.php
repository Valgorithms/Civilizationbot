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

namespace Civ13\Http;

use Byond\Byond;
use Civ13\Calendar\Endpoint as CalendarEndpoint;
use Civ13\Civ13;
use Civ13\GameServer;
use Civ13\HttpHandler;
use Civ13\ServerDirectory\ByondStatusProbe;
use Civ13\ServerDirectory\Directory;
use Civ13\ServerDirectory\Endpoint as DirectoryEndpoint;
use Discord\Discord;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\Http\Message\Response as HttpResponse;

/**
 * Registers public info, calendar, directory, static website, and per-server read endpoints.
 */
final class SiteRouteController
{
    public const string HTMLDIR = '/html';

    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly HttpHandler $httpHandler,
        private readonly string $basedir,
        private readonly int $httpPort,
        private readonly \Closure $option,
        private readonly \Closure $channelId,
        private readonly \Closure $gameservers,
        private readonly \Closure $verifier,
        private readonly \Closure $ss14verifier,
        private readonly \Closure $calendarSync,
        private readonly \Closure $githubUrl,
        private readonly \Closure $discordInvite,
        private readonly \Closure $createEmbed,
        private readonly ?LoopInterface $loop = null,
    ) {
    }

    public function registerPublicRoutes(): void
    {
        if (($calendar = ($this->calendarSync)()) !== null && $calendar->exposesHttp()) {
            $endpoint = new CalendarEndpoint($calendar->authority(), static fn () => $calendar->snapshot());
            $this->httpHandler->offsetSet(
                CalendarEndpoint::PATH,
                static fn (ServerRequestInterface $request, string $path, bool $whitelisted): HttpResponse => $endpoint->handle($request),
                false,
                'exact',
                'Read-only sanitized community event snapshot'
            )->setRateLimit(CalendarEndpoint::PATH, 120, 60);
        }

        $this->httpHandler
            ->offsetSets(
                ['/', '/index.html', '/index.php'],
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => ($whitelisted && $method = $this->httpHandler->offsetGet('/botlog', 'handlers'))
                    ? $method($request, $endpoint, $whitelisted)
                    : (($method = $this->httpHandler->offsetGet('/home.html', 'handlers'))
                        ? $method($request, $endpoint, $whitelisted)
                        : new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => 'https://www.valzargaming.com/?login']))
            )
            ->offsetSet('/robots.txt', static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::plaintext('User-agent: *'.PHP_EOL.'Disallow: /'))
            ->offsetSet('/github', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => new HttpResponse(HttpResponse::STATUS_MOVED_PERMANENTLY, ['Location' => (string) ($this->githubUrl)()]))
            ->offsetSet(
                $secEndpoint = '/.well-known/security.txt',
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::plaintext(
                    'Contact: '.($this->githubUrl)().PHP_EOL
                    .'Acknowledgments: https://github.com/orgs/discord-php/teams/contributors'.PHP_EOL
                    .'Preferred-Languages: en'.PHP_EOL
                    ."Canonical: http://{$this->httpHandler->external_ip}:{$this->httpPort}/.well-known/security.txt".PHP_EOL
                    .'Policy: http://valzargaming.com/legal'
                )
            )->setRateLimit($secEndpoint, 1, 10)
            ->offsetSet('/ping', static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::plaintext('Hello wörld!'))
            ->offsetSet(
                '/favicon.ico',
                static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => ($favicon = @file_get_contents('favicon.ico'))
                    ? new HttpResponse(HttpResponse::STATUS_OK, ['Content-Type' => 'image/x-icon', 'Cache-Control' => 'public, max-age=2592000'], $favicon)
                    : new HttpResponse(HttpResponse::STATUS_NOT_FOUND, ['Content-Type' => 'text/plain'], 'Unable to access `favicon.ico`')
            )
            ->offsetSet('/bancheck_centcom', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleBancheckCentcom($request))
            ->offsetSet('/verified', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleVerifiedList(), false)
            ->offsetSet('/ss14verified', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleSs14VerifiedList(), false)
            ->offsetSet($contact = '/contact', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleContact($request))
            ->setRateLimit($contact, 1, 43200);

        if ($github = ($this->githubUrl)()) {
            $this->httpHandler->offsetSet('/github', static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => $github]));
        }
        if ($invite = ($this->discordInvite)()) {
            $this->httpHandler->offsetSet('/discord', static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => $invite]));
        }
    }

    public function registerLauncherDirectoryEndpoint(): ?Directory
    {
        $providers = ($this->option)('launcher_directory', []);
        $statusTargets = ($this->option)('launcher_directory_status_targets', []);
        if (! $providers && ! $statusTargets) {
            return null;
        }
        try {
            $directory = new Directory(
                $providers,
                ($this->gameservers)(),
                ByondStatusProbe::create($this->loop ?? $this->discord->getLoop()),
                statusTargets: $statusTargets
            );
        } catch (\InvalidArgumentException $error) {
            $this->logger->warning('Launcher directory disabled: '.$error->getMessage());

            return null;
        }
        $endpoint = new DirectoryEndpoint($directory);
        $this->httpHandler->offsetSet(
            Directory::PATH,
            static fn (ServerRequestInterface $request, string $path, bool $whitelisted): HttpResponse => $endpoint->handle($request),
            false,
            'exact',
            'Read-only, online-only launcher server directory'
        )->setRateLimit(Directory::PATH, 600, 60);

        return $directory;
    }

    public function registerServerLogRoutes(GameServer $gameserver): void
    {
        $serverEndpoint = '/'.$gameserver->key;
        $this->httpHandler
            ->offsetSet($serverEndpoint.'/bans', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleServerBans($gameserver))
            ->offsetSet($serverEndpoint.'/playerlogs', static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => self::readPlainServerLog($gameserver->basedir.Civ13::playerlogs), true)
            ->offsetSet($serverEndpoint.'/ooclogs', static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => self::readPlainServerLog($gameserver->basedir.Civ13::ooc_path), true);
    }

    public function registerWebsiteEndpoints(): void
    {
        if (! is_dir($dirPath = $this->basedir.self::HTMLDIR) && ! mkdir($dirPath, 0664, true)) {
            $this->logger->error('Failed to create `/html` directory');

            return;
        }
        $files = [];
        foreach (new \DirectoryIterator($dirPath) as $file) {
            if ($file->isDot() || ! $file->isFile() || $file->getExtension() !== 'html') {
                continue;
            }
            $files[] = substr($file->getPathname(), strlen($dirPath));
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($files as $file) {
            if (! $fileContent = @file_get_contents(substr(self::HTMLDIR, 1).$file)) {
                $this->logger->error("Failed to read file: `$file`");
                continue;
            }
            $this->httpHandler->offsetSet($file, static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::html($fileContent));
            $xml .= "<url><loc>$file</loc></url>";
            $this->logger->info("[HTTP FILE ENDPOINT] `$file`");
        }
        $xml .= '</urlset>';
        $this->httpHandler->offsetSet($endpoint = '/sitemap.xml', static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::xml($xml))->setRateLimit($endpoint, 1, 10);
    }

    private function handleBancheckCentcom(ServerRequestInterface $request): HttpResponse
    {
        $params = $request->getQueryParams();
        if (! isset($params['ckey'])) {
            return HttpResponse::plaintext('`ckey` must be included as a query parameter')->withStatus(HttpResponse::STATUS_BAD_REQUEST);
        }
        $ckey = (string) $params['ckey'];
        if (is_numeric($ckey)) {
            $verifier = ($this->verifier)();
            if (! $item = $verifier?->get('discord', $ckey)) {
                return HttpResponse::plaintext("Unable to locate Byond username for Discord ID `$ckey`")->withStatus(HttpResponse::STATUS_BAD_REQUEST);
            }
            $ckey = $item['ss13'];
        }
        if (! $json = Byond::bansearch_centcom($ckey, false)) {
            return HttpResponse::plaintext("Unable to locate bans for `$ckey` on CentCom")->withStatus(HttpResponse::STATUS_OK);
        }

        return new HttpResponse(HttpResponse::STATUS_OK, ['Content-Type' => 'application/json'], $json);
    }

    private function handleVerifiedList(): HttpResponse
    {
        $verifier = ($this->verifier)();
        if (isset($verifier->readOnly) && $verifier->readOnly && ! $verifier->hostedStatus()['available']) {
            return HttpResponse::json(['error' => 'Hosted verification unavailable', 'source' => $verifier->hostedStatus()])->withStatus(503);
        }

        return HttpResponse::json($verifier->verified->filter(static fn ($item) => $item['ss13'] && $item['discord'])->toArray());
    }

    private function handleSs14VerifiedList(): HttpResponse
    {
        $ss14 = ($this->ss14verifier)();

        return $ss14 === null
            ? HttpResponse::json(['error' => 'SS14 verification unavailable'])->withStatus(503)
            : HttpResponse::json($ss14->toArray());
    }

    private function handleContact(ServerRequestInterface $request): HttpResponse
    {
        $parsedBody = $request->getParsedBody();
        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $ckey = htmlspecialchars((string) ($parsedBody['ckey'] ?? 'Anonymous'));
        $email = htmlspecialchars((string) ($parsedBody['email'] ?? 'No email provided'));
        $messageContent = htmlspecialchars((string) ($parsedBody['message'] ?? 'No message provided'));

        $embed = ($this->createEmbed)()
            ->addFieldValues('IP', $ip)
            ->addFieldValues('Byond Username', $ckey)
            ->addFieldValues('Email', $email)
            ->addFieldValues('Message', $messageContent)
            ->setAuthor('Anonymous', $this->discord->avatar);
        if (($verifier = ($this->verifier)()) && ($item = $verifier->getVerifiedItem(Civ13::sanitizeInput($ckey)))) {
            if (isset($item['discord']) && $user = $this->discord->users->get('id', $item['discord'])) {
                $embed->setAuthor("{$user->username} ({$user->id})", $user->avatar ?? $this->discord->avatar);
            }
        }
        $this->logger->info(sprintf('[CONTACT FORM] IP: %s, Byond Username: %s, message %d chars', $ip, $ckey, strlen($messageContent)));
        if (($emailChannel = ($this->channelId)('email')) !== null && $channel = $this->discord->getChannel($emailChannel)) {
            $channel->sendMessage(Civ13::createBuilder()->addEmbed($embed));
        }

        return HttpResponse::plaintext('Form submitted successfully');
    }

    private function handleServerBans(GameServer $gameserver): HttpResponse
    {
        if (! file_exists($bans = $gameserver->basedir.Civ13::bans)) {
            return HttpResponse::plaintext("Unable to access `$bans`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (! $content = @file_get_contents($bans)) {
            return HttpResponse::plaintext("Unable to read `$bans`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        $rows = explode('|||', trim($content));
        $json = [];
        $id = 0;
        foreach ($rows as $data) {
            if (! $ban = explode(';', $data)) {
                continue;
            }
            if (! isset($ban[10])) {
                continue;
            }
            $banType = str_replace(PHP_EOL, '', $ban[0]);
            $dateTime = new \DateTime(str_replace('.', ':', $ban[5]));
            $bannedOnTs = $dateTime->getTimestamp();
            $d = explode(' ', $ban[7]);
            $expiresIn = strtotime('+'.intval($d[2] ?? 0).' '.($d[3] ?? 'seconds'), $bannedOnTs);

            $json[] = [
                'id' => $id++,
                'banType' => $banType,
                'ckey' => $ban[8],
                'bannedOn' => date('c', $bannedOnTs),
                'bannedBy' => $ban[4],
                'reason' => $ban[3],
                'expires' => date('c', $expiresIn ?: $bannedOnTs),
                'unbannedBy' => null,
                'jobBans' => null,
            ];
        }

        return (new HttpResponse(HttpResponse::STATUS_OK, ['Content-Type' => 'application/json'], (string) json_encode($json)))
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    private static function readPlainServerLog(string $path): HttpResponse
    {
        if (! file_exists($path)) {
            return HttpResponse::plaintext("Unable to access `$path`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (! $return = @file_get_contents($path)) {
            return HttpResponse::plaintext("Unable to read `$path`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }

        return HttpResponse::plaintext($return);
    }
}
