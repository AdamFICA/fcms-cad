<?php
/**
 * Reusable size-label helper for CAD Repo generators.
 * Uses SolidCraft's native bold sketch text. Other generators can call
 * cad_label_commands() with a list of labels on any planar face.
 *
 * Label: ['text'=>string, 'center'=>[x,y,z], 'x_dir'=>[...], 'y_dir'=>[...]]
 * x_dir is the reading direction; x_dir × y_dir is the outward face normal.
 */
if (!function_exists('cad_label_mm')) {
function cad_label_mm(float $v): string {
    $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    return ($s === '' || $s === '-0') ? '0 mm' : $s . ' mm';
}

function cad_label_size(float $d): string {
    $s = rtrim(rtrim(number_format($d, 2, '.', ''), '0'), '.');
    return $s;
}

/** Conservative width of bold text in mm. */
function cad_label_width(string $text, float $height): float {
    $w = 0.0;
    foreach (str_split($text) as $ch) {
        if ($ch === '.' || $ch === ',' || $ch === ' ') $w += 0.56;
        else $w += 0.80;
    }
    return $w * $height + 0.2;
}

/**
 * Return SolidCraft commands for labels.
 * Options: height (default 4.5), depth (0.6), style embossed|recessed|none,
 * separate (true => separate body named label_body), target (body), label_body.
 */
function cad_label_commands(array $labels, array $opt = []): array {
    $style = (string)($opt['style'] ?? 'embossed');
    if ($style === 'none' || !$labels) return [];
    $height = max(4.0, (float)($opt['height'] ?? 4.5));
    $depth = (float)($opt['depth'] ?? 0.6);
    $separate = !empty($opt['separate']) && $style === 'embossed';
    $target = (string)($opt['target'] ?? 'Bin');
    $labelBody = (string)($opt['label_body'] ?? 'SizeLabels');
    $prefix = (string)($opt['prefix'] ?? 'SizeLabel');
    $cmds = [];
    $add = static function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };

    // Labels on the same face plane share one sketch and one boolean.
    $groups = [];
    foreach ($labels as $lab) {
        $xd = array_map('floatval', $lab['x_dir'] ?? [1, 0, 0]);
        $yd = array_map('floatval', $lab['y_dir'] ?? [0, 1, 0]);
        $n = [
            $xd[1] * $yd[2] - $xd[2] * $yd[1],
            $xd[2] * $yd[0] - $xd[0] * $yd[2],
            $xd[0] * $yd[1] - $xd[1] * $yd[0],
        ];
        $p = array_map('floatval', $lab['center']);
        $off = $p[0] * $n[0] + $p[1] * $n[1] + $p[2] * $n[2];
        $key = implode(',', array_map(static fn($v) => number_format($v, 4, '.', ''), array_merge($xd, $yd, [$off])));
        if (!isset($groups[$key])) $groups[$key] = ['origin' => $p, 'x' => $xd, 'y' => $yd, 'n' => $n, 'items' => []];
        $o = $groups[$key]['origin'];
        $d = [$p[0] - $o[0], $p[1] - $o[1], $p[2] - $o[2]];
        $groups[$key]['items'][] = [
            'text' => (string)$lab['text'],
            'at' => [
                round($d[0] * $xd[0] + $d[1] * $xd[1] + $d[2] * $xd[2], 4),
                round($d[0] * $yd[0] + $d[1] * $yd[1] + $d[2] * $yd[2], 4),
            ],
        ];
    }

    $g = 0;
    foreach ($groups as $group) {
        $g++;
        $name = $prefix . $g;
        $o = $group['origin'];
        $add('sketch.create', ['plane' => [
            'origin' => [cad_label_mm($o[0]), cad_label_mm($o[1]), cad_label_mm($o[2])],
            'x_dir' => array_map(static fn($v) => round($v, 6), $group['x']),
            'y_dir' => array_map(static fn($v) => round($v, 6), $group['y']),
        ], 'name' => $name]);
        foreach ($group['items'] as $it) {
            $t = $opt['text_params'] ?? [];
            $add('sketch.text', array_merge([
                'text' => $it['text'], 'at' => $it['at'], 'height' => cad_label_mm($height),
                'bold' => true, 'align' => 'center', 'vertical_align' => 'middle',
            ], $t));
        }
        $add('sketch.finish', new stdClass());
        if ($style === 'recessed') {
            $add('solid.extrude', ['distance' => cad_label_mm($depth), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$target], 'name' => $name . 'Cut']);
        } elseif ($separate) {
            $add('solid.extrude', ['distance' => cad_label_mm($depth), 'operation' => 'new', 'body_name' => $g === 1 ? $labelBody : $labelBody . $g, 'name' => $name . 'Body']);
        } else {
            $add('solid.extrude', ['distance' => cad_label_mm($depth), 'operation' => 'join', 'targets' => [$target], 'name' => $name . 'Raise']);
        }
    }
    return $cmds;
}
}

/**
 * Split an existing Bambu 3MF's first object into the main body and a separate
 * size-label part. Both parts remain components of the same object, so they stay
 * aligned while each can be assigned its own filament in Bambu Studio.
 */
function cad_label_split_3mf(string $path, float $minLabelZ, float $maxMainZLabel = 0.0): array {
    $entries=cad_zip_read($path);
    $modelKey='3D/Objects/object_1.model';
    if(!isset($entries[$modelKey],$entries['3D/3dmodel.model'],$entries['Metadata/model_settings.config'])){
        return ['ok'=>false,'error'=>'Could not read the .3mf to separate the labels.'];
    }
    $xml=$entries[$modelKey];
    unset($entries[$modelKey]);
    $headEnd=strpos($xml,'<resources');
    if($headEnd===false || !preg_match('/<object id="(\d+)"[^>]*>\s*<mesh>/',$xml,$mo)){
        return ['ok'=>false,'error'=>'Unexpected .3mf mesh structure.'];
    }
    $header=substr($xml,0,$headEnd);
    $mainId=(int)$mo[1];
    $tmpIn=tempnam(sys_get_temp_dir(),'cadlabels');
    $tmpOut=tempnam(sys_get_temp_dir(),'cadlabels');
    $in=null;$out=null;
    try{
        if($tmpIn===false||$tmpOut===false||file_put_contents($tmpIn,$xml)===false)throw new RuntimeException('Could not create temporary label files.');
        unset($xml);

        $root=$entries['3D/3dmodel.model'];
        preg_match_all('/(?:<object id=|objectid=)"(\d+)"/',$root,$ids);
        $labelId=max(array_merge([2,$mainId],array_map('intval',$ids[1])))+1;

        // Parse one mesh element per line and keep connectivity in compact arrays.
        $in=fopen($tmpIn,'rb');
        $nv=0;$nt=0;
        while(($line=fgets($in))!==false){
            $l=ltrim($line);
            if(str_starts_with($l,'<vertex ')) $nv++;
            elseif(str_starts_with($l,'<triangle ')) $nt++;
        }
        if(!$nv||!$nt)return ['ok'=>false,'error'=>'The .3mf mesh is empty.'];
        $parent=new SplFixedArray($nv);
        $zmin=new SplFixedArray($nv);
        for($i=0;$i<$nv;$i++)$parent[$i]=$i;
        $find=static function(int $a)use(&$parent):int{
            while($parent[$a]!==$a){
                $g=$parent[$parent[$a]];
                $parent[$a]=$g;
                $a=$g;
            }
            return $a;
        };
        rewind($in);$vi=0;
        while(($line=fgets($in))!==false){
            $l=ltrim($line);
            if(str_starts_with($l,'<vertex ')){
                if(!preg_match('/z="([^"]+)"/',$l,$m))throw new RuntimeException('Unexpected .3mf vertex.');
                $zmin[$vi++]=(float)$m[1];
            }elseif(str_starts_with($l,'<triangle ')){
                if(sscanf($l,'<triangle v1="%d" v2="%d" v3="%d"',$a,$b,$c)!==3)throw new RuntimeException('Unexpected .3mf triangle.');
                foreach([$b,$c] as $v){
                    $ra=$find($a);$rb=$find((int)$v);
                    if($ra!==$rb){
                        $keep=min($ra,$rb);$drop=max($ra,$rb);
                        $parent[$drop]=$keep;
                        if($zmin[$drop]<$zmin[$keep])$zmin[$keep]=$zmin[$drop];
                    }
                }
            }
        }

        $vc=[0,0];$tc=[0,0];
        rewind($in);$vi=0;
        // Encode each remapped vertex as twice its new index plus its group.
        $groups=new SplFixedArray($nv);
        while(($line=fgets($in))!==false){
            if(str_starts_with(ltrim($line),'<vertex ')){
                $r=$find($vi);
                $groups[$vi++]=$zmin[$r]>=$minLabelZ-0.05?1:0;
            }
        }
        // The lookup closure remains valid; replace parent values only after all lookups.
        unset($find,$zmin);
        $out=fopen($tmpOut,'wb');
        if(!$out)throw new RuntimeException('Could not write temporary label files.');
        fwrite($out,$header."<resources>\n");
        foreach([0,1] as $g){
            $id=$g===0?$mainId:$labelId;
            fwrite($out,'  <object id="'.$id.'" p:UUID="'.cad_uuid().'" type="model"><mesh><vertices>'."\n");
            rewind($in);$vi=0;$buf='';
            while(($line=fgets($in))!==false){
                $l=ltrim($line);
                if(str_starts_with($l,'<vertex ')){
                    if($g===0){
                        if($groups[$vi]===0)$parent[$vi]=2*($vc[0]++);
                    }elseif($groups[$vi]===1){
                        $parent[$vi]=2*($vc[1]++);
                    }
                    if($groups[$vi]===$g)$buf.=$l;
                    $vi++;
                }
                if(strlen($buf)>1048576){fwrite($out,$buf);$buf='';}
            }
            fwrite($out,$buf);$buf='';
            fwrite($out,"</vertices><triangles>\n");
            rewind($in);
            while(($line=fgets($in))!==false){
                $l=ltrim($line);
                if(str_starts_with($l,'<triangle ')){
                    sscanf($l,'<triangle v1="%d" v2="%d" v3="%d"',$a,$b,$c);
                    if($groups[$a]===$g){
                        $x=$parent[$a]>>1;$y=$parent[$b]>>1;$z=$parent[$c]>>1;
                        $buf.='<triangle v1="'.$x.'" v2="'.$y.'" v3="'.$z."\"/>\n";
                        $tc[$g]++;
                    }
                }
                if(strlen($buf)>1048576){fwrite($out,$buf);$buf='';}
            }
            fwrite($out,$buf);unset($buf);
            fwrite($out,"</triangles></mesh></object>\n");
        }
        fwrite($out,"</resources>\n<build/>\n</model>\n");
        fclose($out);$out=null;
        fclose($in);$in=null;
        unset($parent,$groups);
        if(!$tc[0]||!$tc[1])return ['ok'=>false,'error'=>'Could not separate the raised labels from the holder in the .3mf.'];
        $entries[$modelKey]=['file'=>$tmpOut];
        $component='<component p:path="/'.$modelKey.'" objectid="'.$labelId.'" p:UUID="'.cad_uuid().'" transform="1 0 0 0 1 0 0 0 1 0 0 0"/>';
        $pos=strpos($root,'</components>');
        if($pos===false)return ['ok'=>false,'error'=>'Unexpected .3mf assembly structure.'];
        $entries['3D/3dmodel.model']=substr_replace($root,$component."\n   ",$pos,0);

        $ms=$entries['Metadata/model_settings.config'];
        $end=strpos($ms,'</object>');
        if($end===false)return ['ok'=>false,'error'=>'Unexpected .3mf part settings.'];
        $part='    <part id="'.$labelId.'" subtype="normal_part">'."\n"
            .'      <metadata key="name" value="Size labels"/>'."\n"
            .'      <metadata key="extruder" value="1"/>'."\n"
            .'      <metadata key="matrix" value="1 0 0 0 0 1 0 0 0 0 1 0 0 0 0 1"/>'."\n"
            .'      <metadata key="source_volume_id" value="1"/>'."\n"
            .'      <mesh_stat face_count="'.$tc[1].'" edges_fixed="0" degenerate_facets="0" facets_removed="0" facets_reversed="0" backwards_edges="0"/>'."\n"
            ."    </part>\n  ";
        $ms=substr_replace($ms,$part,$end,0);
        $firstPart=strpos($ms,'<part ');
        $firstEnd=strpos($ms,'</part>',$firstPart);
        $ms=substr_replace($ms,preg_replace('/face_count="\d+"/','face_count="'.$tc[0].'"',substr($ms,$firstPart,$firstEnd-$firstPart)),$firstPart,$firstEnd-$firstPart);
        $entries['Metadata/model_settings.config']=$ms;
        cad_zip_write($path,$entries);
        return ['ok'=>true,'label_triangles'=>$tc[1]];
        }finally{
            if(is_resource($in))fclose($in);
            if(is_resource($out))fclose($out);
            if($tmpIn!==false)@unlink($tmpIn);
            if($tmpOut!==false)@unlink($tmpOut);
        }
    }
