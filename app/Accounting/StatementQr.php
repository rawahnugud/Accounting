<?php
declare(strict_types=1);
namespace App\Accounting;

/** Fixed QR Model 2 version 5-L, byte mode, mask 0. One 108-byte block + 26 check bytes. */
final class StatementQr
{
    private static function multiply(int $a,int $b): int
    {
        $n=0;
        while ($b) {
            if ($b&1) $n^=$a;
            $a=($a<<1)^(($a&128)?0x11d:0);
            $b>>=1;
        }
        return $n;
    }

    public static function png(string $url): string
    {
        if (strlen($url)>106) throw new \LengthException('Verification URL too long');
        $bits='0100'.sprintf('%08b',strlen($url));
        foreach (str_split($url) as $c) $bits.=sprintf('%08b',ord($c));
        $data=array_map('bindec',str_split($bits.'0000',8));
        for ($i=0;count($data)<108;$i++) $data[]=$i%2?17:236;
        $g=[1]; $root=1;
        for ($i=0;$i<26;$i++) {
            $g[]=0;
            for ($j=$i+1;$j>0;$j--) $g[$j]^=self::multiply($g[$j-1],$root);
            $root=self::multiply($root,2);
        }
        $work=array_merge($data,array_fill(0,26,0));
        for ($i=0;$i<108;$i++) {
            $factor=$work[$i];
            foreach ($g as $j=>$v) $work[$i+$j]^=self::multiply($v,$factor);
        }
        $bits='';
        foreach (array_merge($data,array_slice($work,108)) as $v) $bits.=sprintf('%08b',$v);
        $bits.='0000000';
        $m=array_fill(0,37,array_fill(0,37,null));
        for ($i=0;$i<37;$i++) $m[6][$i]=$m[$i][6]=1-$i%2;
        foreach ([[3,3],[33,3],[3,33],[30,30]] as [$cx,$cy]) {
            $align=$cx===30; $radius=$align?2:4;
            for ($y=max(0,$cy-$radius);$y<=min(36,$cy+$radius);$y++)
                for ($x=max(0,$cx-$radius);$x<=min(36,$cx+$radius);$x++) {
                    $d=max(abs($x-$cx),abs($y-$cy));
                    $m[$y][$x]=$align?$d!==1:($d!==2 && $d!==4);
                }
        }
        for ($i=0;$i<15;$i++) {
            $b=(0x77c4>>$i)&1;
            if ($i<8) $m[$i<6?$i:$i+1][8]=$m[8][36-$i]=$b;
            else $m[8][$i===8?7:14-$i]=$m[22+$i][8]=$b;
        }
        $m[29][8]=1;
        $p=0; $up=true;
        for ($right=36;$right>0;$right-=2) {
            if ($right===6) $right--;
            for ($i=0;$i<37;$i++) {
                $y=$up?36-$i:$i;
                foreach ([$right,$right-1] as $x) if ($m[$y][$x]===null)
                    $m[$y][$x]=(int)$bits[$p++] ^ (1-($x+$y)%2);
            }
            $up=!$up;
        }
        $im=imagecreate(450,450);
        imagecolorallocate($im,255,255,255);
        $black=imagecolorallocate($im,0,0,0);
        foreach ($m as $y=>$row) foreach ($row as $x=>$on) if ($on)
            imagefilledrectangle($im,40+10*$x,40+10*$y,49+10*$x,49+10*$y,$black);
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }
}
