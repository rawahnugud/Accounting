<?php
declare(strict_types=1);
namespace App\Security;

use DomainException;

/** Short-lived, private checked CSV data; only its originating administrator/branch can commit or cancel it. */
final class ImportStage
{
    public function __construct(private string $dir) {}

    public function save(array $files,int $branch,int $owner,string $kind,string $what,int $target=0,?string $digest=null): string
    {
        if (!is_dir($this->dir) && !mkdir($this->dir,0700,true) && !is_dir($this->dir)) {
            throw new DomainException('The checked files could not be saved. Try again.');
        }
        // Clear expired stages without racing a running import.
        foreach (glob($this->dir.'/*.json') ?: [] as $path) {
            if (!preg_match('/^[a-f0-9]{32}\.json$/D',basename($path)) || (@filemtime($path) ?: 0)>=time()-3600) { continue; }
            $handle=@fopen($path,'rb');
            if ($handle) {
                if (flock($handle,LOCK_EX|LOCK_NB)) { @unlink($path); }
                fclose($handle);
            }
        }
        $token=bin2hex(random_bytes(16));
        $path=$this->dir.'/'.$token.'.json';
        $data=json_encode(compact('files','branch','owner','kind','what','target','digest'),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $mask=umask(0077);
        try { $handle=@fopen($path,'xb'); } finally { umask($mask); }
        if (!$handle) { throw new DomainException('The checked files could not be saved. Try again.'); }
        try {
            if (!flock($handle,LOCK_EX) || fwrite($handle,$data)!==strlen($data) || !fflush($handle)) {
                @unlink($path);
                throw new DomainException('The checked files could not be saved. Try again.');
            }
        } finally { fclose($handle); }
        return $token;
    }

    /** A successful callback retires the stage. A rejected import remains available for retry. */
    public function consume(string $token,int $branch,int $owner,callable $operation): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$token)) { throw new DomainException('The checked files are no longer available. Upload them again.'); }
        $path=$this->dir.'/'.$token.'.json';
        $handle=@fopen($path,'rb');
        if (!$handle) { throw new DomainException('The checked files are no longer available. Upload them again.'); }
        try {
            if (!flock($handle,LOCK_EX)) { throw new DomainException('The checked files are no longer available. Upload them again.'); }
            clearstatcache(true,$path);
            if (!is_file($path) || filemtime($path)<time()-3600) { throw new DomainException('The checked files are no longer available. Upload them again.'); }
            $saved=json_decode(stream_get_contents($handle),true);
            if (!is_array($saved) || ($saved['owner'] ?? null)!==$owner || ($saved['branch'] ?? null)!==$branch) {
                throw new DomainException('The checked files are no longer available. Upload them again.');
            }
            $result=$operation($saved);
            if ($result['ok']) { @unlink($path); }
            return $result;
        } finally { fclose($handle); }
    }
}
