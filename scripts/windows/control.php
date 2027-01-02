<?php
declare(strict_types=1);
require __DIR__.'/../../src/Civ13/PortableProfile.php';
require __DIR__.'/../../src/Civ13/PortableProcess.php';
require __DIR__.'/../../src/Civ13/DefaultBranchGuard.php';
use Civ13\PortableProfile;
use Civ13\PortableProcess;
try {
    $json=in_array($argv[1] ?? '',['status','check-update'],true);
    if (count($argv)!==3 || !in_array($argv[1],['check','start','stop','update','repair','status','check-update'],true)) { throw new RuntimeException('Usage: php control.php check|start|stop|update|repair|status|check-update ABSOLUTE_PROFILE'); }
    $profile=PortableProfile::load($argv[2]);
    PortableProfile::assertRoot($profile, dirname(__DIR__, 2));
    if ($argv[1]==='stop') { PortableProcess::requestStop($profile['state_dir']); exit(0); }
    // status and check-update print one JSON line for the Civ13 launcher; neither starts, stops or merges.
    if ($argv[1]==='status') { echo json_encode(['ok'=>true]+PortableProcess::status($profile['state_dir']),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n"; exit(0); }
    if ($argv[1]==='check-update') {
        $running=PortableProcess::status($profile['state_dir'])['running'];
        $gitCheck=\Civ13\DefaultBranchGuard::check($profile['root']);
        $deps=['count'=>0,'packages'=>[]];
        if (($gitCheck['fresh'] ?? false) && (($gitCheck['can_update'] ?? false) || ($gitCheck['behind'] ?? 0) === 0)) {
            $deps=\Civ13\DefaultBranchGuard::checkDependencies($profile['root']);
            if (($gitCheck['behind'] ?? 0) === 0 && ($gitCheck['reason'] ?? '') === 'already up to date' && $deps['count'] > 0 && \Civ13\DefaultBranchGuard::canUpdateDependencies($profile['root'])) {
                $gitCheck['can_update']=true;
                $gitCheck['reason']=$deps['count'].' dependency update'.($deps['count']===1?'':'s').' available';
            }
        }
        echo json_encode(['ok'=>true]+$gitCheck+['dependency_updates'=>$deps['count'],'dependencies'=>$deps['packages'],'running'=>$running],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
        exit(0);
    }
    $errors=PortableProfile::preflight($profile,extension_loaded(...));
    if ($errors!==[]) { throw new RuntimeException(implode('; ',$errors)); }
    if ($argv[1]==='check') { echo "Preflight passed; not started\n"; exit(0); }
    // repair: whatever the source check refused for, set local work aside (stash / backup branch) and
    // fast-forward a clean main to origin/main, then refresh Composer dependencies when possible.
    if ($argv[1]==='repair') {
        $lock=PortableProcess::lock($profile['state_dir']);
        try {
            $repaired=\Civ13\DefaultBranchGuard::repair($profile['root']);
            $deps=($repaired['restored_composer_lock'] ?? false) ? ['ok'=>true,'updated'=>false,'count'=>0,'packages'=>[]] : \Civ13\DefaultBranchGuard::updateDependencies($profile['root']);
            echo json_encode($repaired+['dependencies_updated'=>$deps['updated'],'dependency_updates'=>$deps['count'],'dependencies'=>$deps['packages']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
        }
        finally { fclose($lock); }
        exit(0);
    }
    if ($argv[1]==='update') {
        $lock=PortableProcess::lock($profile['state_dir']);
        try {
            $verified=\Civ13\DefaultBranchGuard::verify($profile['root'],true);
            $deps=\Civ13\DefaultBranchGuard::updateDependencies($profile['root']);
            echo json_encode($verified+['dependencies_updated'=>$deps['updated'],'dependency_updates'=>$deps['count'],'dependencies'=>$deps['packages']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
        }
        finally { fclose($lock); }
        exit(0);
    }
    // A source check never keeps the bot from booting (Val, 2026-11-13): it warns and starts the
    // current checkout. Update or "Repair and update" in the launcher fixes what it reports.
    $sourceWarning=static function(string $root): void {
        try { \Civ13\DefaultBranchGuard::verify($root); }
        catch (RuntimeException $error) { fwrite(STDERR,'Source check warning (starting anyway): '.$error->getMessage().PHP_EOL); }
    };
    $sourceWarning($profile['root']);
    if (is_file($profile['state_dir'].'/stop.request')) { throw new RuntimeException('Unresolved stop request; inspect previous instance before starting'); }
    // Clear a stale reload request only when no instance holds the lock; a live
    // instance's pending reload must survive a second start attempt.
    $lock=PortableProcess::lock($profile['state_dir']);
    PortableProcess::consumeReload($profile['state_dir']);
    fclose($lock);
    putenv('CIVILIZATIONBOT_PROFILE='.$argv[2]);
    do {
        $pipes=[];
        $process=PortableProcess::start(PortableProcess::argv(PHP_BINARY,$profile['root']),$profile['state_dir'],static function($args,$descriptors,$cwd,$options) use (&$pipes) { return proc_open($args,$descriptors,$pipes,$cwd,null,$options); });
        if (!is_resource($process)) { throw new RuntimeException('Child process creation failed'); }
        fclose($pipes[0]);
        // Foreground supervision avoids unowned background PHP copies; Ctrl+C is not a game stop.
        $exit=proc_close($process);
        // reloadconfig: relaunch so the child rereads the profile and environment. Hold the
        // instance lock while deciding, so a concurrent start cannot take the marker; if
        // another instance already owns the lock, it is the live bot and this one stands down.
        try { $lock=PortableProcess::lock($profile['state_dir']); } catch (RuntimeException) { $lock=null; }
        $reload=$lock!==null && PortableProcess::consumeReload($profile['state_dir']) && !is_file($profile['state_dir'].'/stop.request');
        if ($lock!==null) { fclose($lock); }
        // Recheck the profile and source first, so a broken edit stops here instead of looping.
        if ($reload) {
            $profile=PortableProfile::load($argv[2]);
            PortableProfile::assertRoot($profile, dirname(__DIR__, 2));
            $errors=PortableProfile::preflight($profile,extension_loaded(...));
            if ($errors!==[]) { throw new RuntimeException('Reload refused: '.implode('; ',$errors)); }
            $sourceWarning($profile['root']);
        }
    } while ($reload);
    exit($exit);
} catch (Throwable $error) {
    if ($json ?? false) { echo json_encode(['ok'=>false,'error'=>$error->getMessage()],JSON_UNESCAPED_SLASHES)."\n"; }
    fwrite(STDERR,'Portable control failed: '.$error->getMessage().PHP_EOL); exit(1);
}
