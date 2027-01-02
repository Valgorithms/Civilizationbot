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

use Discord\Discord;

/**
 * Renders HTML views for `/botlog`, `/botlog2`, and `/get-channels`.
 */
final class BotlogRenderer
{
    public static function renderChannelsHtml(Discord $discord): string
    {
        $doc = new \DOMDocument();
        $html = $doc->createElement('html');
        $body = $doc->createElement('body');

        $input = $doc->createElement('input');
        $input->setAttribute('type', 'text');
        $input->setAttribute('placeholder', 'Enter message');
        $input->setAttribute('style', 'margin-left: 10px;');
        $input->setAttribute('id', 'message-input');
        $body->appendChild($input);

        $body->appendChild($doc->createElement('h2', 'Guilds'));
        $html->appendChild($doc->createElement('style', '.guild { margin-bottom: 20px; }'));

        foreach ($discord->guilds as $guild) {
            $guildDiv = $doc->createElement('div');
            $guildDiv->setAttribute('class', 'guild');
            $guildName = $doc->createElement('h3');
            $a = $doc->createElement('a', $guild->name);
            $a->setAttribute('href', 'https://discord.com/channels/'.$guild->id);
            $a->setAttribute('target', '_blank');
            $guildName->appendChild($a);
            $guildDiv->appendChild($guildName);
            $guildDiv->appendChild($doc->createElement('style', '.channel { margin-left: 20px; }'));

            $channels = $guild->channels
                ->filter(static fn ($channel) => $channel->isTextBased())
                ->sort(static fn ($a, $b) => $a->position <=> $b->position);

            foreach ($channels as $channel) {
                $channelDiv = $doc->createElement('div');
                $channelDiv->setAttribute('class', 'channel');
                $channelName = $doc->createElement('div');
                $channelSpan = $doc->createElement('span');
                $a = $doc->createElement('a', $channel->name);
                $a->setAttribute('href', 'https://discord.com/channels/'.$guild->id.'/'.$channel->id);
                $a->setAttribute('target', '_blank');
                $channelSpan->appendChild($a);
                $channelName->appendChild($channelSpan);

                $button = $doc->createElement('button', 'Send Message');
                $button->setAttribute('onclick', "sendMessage('{$channel->id}')");
                $button2 = $doc->createElement('button', 'Send Embed');
                $button2->setAttribute('onclick', "sendEmbed('{$channel->id}')");
                $channelName->appendChild($doc->createTextNode(' '));
                $channelName->appendChild($button);
                $channelName->appendChild($button2);

                $channelDiv->appendChild($channelName);
                $guildDiv->appendChild($channelDiv);
            }

            $body->appendChild($guildDiv);
        }

        $body->appendChild($doc->createElement('script', '
            function sendMessage(channelId) {
                var input = document.querySelector(`#message-input`);
                var message = input.value;
                input.value = \'\';
                fetch("/send-message?channel=" + encodeURIComponent(channelId) + "&message=" + encodeURIComponent(message))
                    .then(response => response.json())
                    .then(data => console.log(data))
                    .catch(error => console.error(error));
            }
        '));
        $body->appendChild($doc->createElement('script', '
            function sendEmbed(channelId) {
                var input = document.querySelector(`#message-input`);
                var message = input.value;
                input.value = \'\';
                fetch("/send-embed?channel=" + encodeURIComponent(channelId) + "&message=" + encodeURIComponent(message))
                    .then(response => response.json())
                    .then(data => console.log(data))
                    .catch(error => console.error(error));
            }
        '));

        $html->appendChild($body);
        $doc->appendChild($html);

        return (string) $doc->saveHTML();
    }

    public static function renderBotlogHtml(string $logContent, string $endpoint, string $githubUrl, string $botUsername, int $httpPort): string
    {
        $formatted = str_replace(
            '['.date('Y'),
            '</div><div> ['.date('Y'),
            str_replace([PHP_EOL, '[] []', ' [] '], '</div><div>', $logContent)
        );
        $navButton = $endpoint === '/botlog'
            ? "<button onclick=\"location.href='/botlog2'\">Botlog 2</button>"
            : "<button onclick=\"location.href='/botlog'\">Botlog 1</button>";
        $checked = (isset($_COOKIE['auto-reload']) && $_COOKIE['auto-reload'] === 'true') ? 'checked' : '';

        return '<meta name="color-scheme" content="light dark">'
            .'<div class="button-container">'
            .'<button style="width:8%" onclick="sendGetRequest(\'pull\')">Pull</button>'
            .'<button style="width:8%" onclick="sendGetRequest(\'reset\')">Reset</button>'
            .'<button style="width:8%" onclick="sendGetRequest(\'update\')">Update</button>'
            .'<button style="width:8%" onclick="sendGetRequest(\'restart\')">Restart</button>'
            .'<button style="background-color:black;color:white;display:flex;justify-content:center;align-items:center;height:100%;width:68%;flex-grow:1;" onclick="window.open(\''.$githubUrl.'\')">'.$botUsername.'</button>'
            .'</div>'
            .'<div class="alert-container"></div>'
            .'<div class="checkpoint">'.$formatted.'</div>'
            .'<div class="loading-container"><div class="loading-bar"></div></div>'
            .'<div class="nav-container">'.$navButton.'</div>'
            .'<div class="reload-container"><div class="checkbox-container"><input type="checkbox" id="auto-reload-checkbox" '.$checked.'><label for="auto-reload-checkbox">Auto Reload</label></div><button id="reload-button">Reload</button></div>'
            .'<style>'
            .'.button-container{position:fixed;top:0;left:0;right:0;background-color:#f1f1f1;overflow:hidden}'
            .'.button-container button{float:left;display:block;text-align:center;padding:14px 16px;text-decoration:none;font-size:17px;border:none;cursor:pointer;color:white;background-color:black}'
            .'.button-container button:hover{background-color:#ddd}'
            .'.checkpoint{margin-top:100px}'
            .'.alert-container{position:fixed;top:0;right:0;width:300px;height:100%;overflow-y:scroll;padding:20px;color:black;background-color:black}'
            .'.alert-container div{margin-bottom:10px;padding:10px;background-color:#fff;border:1px solid #ddd}'
            .'.reload-container{position:fixed;bottom:0;left:50%;transform:translateX(-50%);margin-bottom:20px}'
            .'.reload-container button{display:block;color:black;text-align:center;padding:14px 16px;border:none;cursor:pointer}'
            .'.loading-container{position:fixed;top:0;left:0;right:0;bottom:0;background-color:rgba(0,0,0,0.5);display:none}'
            .'.loading-bar{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:0%;height:20px;background-color:white}'
            .'.nav-container{position:fixed;bottom:0;right:0;margin-bottom:20px}'
            .'.nav-container button{display:block;text-align:center;padding:14px 16px;border:none;cursor:pointer;color:white;background-color:black;margin-right:10px}'
            .'.checkbox-container{display:inline-block;margin-right:10px}'
            .'.checkbox-container input[type=checkbox]{display:none}'
            .'.checkbox-container label{display:inline-block;background-color:#ddd;padding:5px 10px;cursor:pointer}'
            .'.checkbox-container input[type=checkbox]:checked+label{background-color:#bbb}'
            .'</style>'
            ."<script>
                var mainScrollArea=document.getElementsByClassName('checkpoint')[0];var scrollTimeout;
                window.onload=function(){if(window.location.href==localStorage.getItem('lastUrl')){mainScrollArea.scrollTop=localStorage.getItem('scrollTop');}else{localStorage.setItem('lastUrl',window.location.href);localStorage.setItem('scrollTop',0);}};
                mainScrollArea.addEventListener('scroll',function(){clearTimeout(scrollTimeout);scrollTimeout=setTimeout(function(){localStorage.setItem('scrollTop',mainScrollArea.scrollTop);},100);});
                function sendGetRequest(ep){var x=new XMLHttpRequest();x.open('GET',window.location.protocol+'//'+window.location.hostname+':{$httpPort}/'+ep,true);x.onload=function(){var a=document.createElement('div');a.innerHTML=x.responseText.replace(/(<([^>]+)>)/gi,'');document.querySelector('.alert-container').appendChild(a);setTimeout(function(){a.remove();},80000);if(ep==='restart'){document.querySelector('.loading-container').style.display='block';setTimeout(function(){location.reload();},80000);}};x.send();}
                var rb=document.getElementById('reload-button'),cb=document.getElementById('auto-reload-checkbox'),iv;
                rb.addEventListener('click',function(){clearInterval(iv);location.reload();});
                cb.addEventListener('change',function(){if(this.checked){iv=setInterval(function(){location.reload();},15000);localStorage.setItem('auto-reload','true');}else{clearInterval(iv);localStorage.setItem('auto-reload','false');}});
                if(localStorage.getItem('auto-reload')=='true'){cb.checked=true;iv=setInterval(function(){location.reload();},15000);}
            </script>";
    }
}
