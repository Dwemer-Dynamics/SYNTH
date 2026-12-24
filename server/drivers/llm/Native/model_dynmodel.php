<?php

$path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;

function removeAndReturnNext(&$array, $value) {
    $key = array_search($value, $array);
    
    if ($key !== false) {
        array_splice($array, $key, 1);
        
        if (isset($array[$key])) {
            return $array[$key];
        }
    }
    
    return current($array);
}

function DMactiveProfileSlug(): string {
    $raw = (string)(\Synth\Bootstrap::config("active_profile") ?? "72dc4b1c501563d149fec99eb45b45f1");
    $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $raw);
    return ($clean !== null && $clean !== '') ? $clean : "72dc4b1c501563d149fec99eb45b45f1";
}

function DMgetCurrentModel() {
    
    $lprof=DMactiveProfileSlug(); // default profile: 72dc4b1c501563d149fec99eb45b45f1 = md5("The Narrator")
    $file=dirname(__DIR__, 3).'/lib'.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."data".DIRECTORY_SEPARATOR."CurrentModel_{$lprof}.json";
    if (!file_exists($file) || getenv("PHPUNIT_TEST")) {
        DMsetCurrentModel(\Synth\Bootstrap::config("CONNECTORS")[0]);
    }

    $cmj=file_get_contents($file);

    $s_res = json_decode($cmj,true);
    return $s_res;

}

function DMgetCurrentModelFile() {
    
    $lprof=DMactiveProfileSlug();
    
    $file=dirname(__DIR__, 3).'/lib'.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."data".DIRECTORY_SEPARATOR."CurrentModel_{$lprof}.json";
    if (!file_exists($file)) {
        return $file;
    }

    return dirname(__DIR__, 3).'/lib'.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."data".DIRECTORY_SEPARATOR."CurrentModel_72dc4b1c501563d149fec99eb45b45f1.json";

}

function DMgetDefaultModelFile() {
    
    $lprof="72dc4b1c501563d149fec99eb45b45f1";
    
    $file=dirname(__DIR__, 3).'/lib'.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."data".DIRECTORY_SEPARATOR."CurrentModel_{$lprof}.json";
    if (!file_exists($file)) {
        $file_def=$file;
        $file=dirname(__DIR__, 3).'/lib'.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."data".DIRECTORY_SEPARATOR."CurrentModel_.json";
        if (!file_exists($file)) {
            Logger::warn("DMgetDefaultModelFile: no default model file found!");
            $model="openrouterjson";
            $file=$file_def;
            $cmj=file_put_contents($file,json_encode($model));
            @chmod($file, 0664);
        }
    }
    
    return $file;
}

function DMsetCurrentModel($model='') {

    $lprof=DMactiveProfileSlug();
    
    $file=dirname(__DIR__, 3).'/lib'.DIRECTORY_SEPARATOR."..".DIRECTORY_SEPARATOR."data".DIRECTORY_SEPARATOR."CurrentModel_{$lprof}.json";

    if (empty($model))
        $model="openrouterjson";
    $cmj=file_put_contents($file,json_encode($model));
    @chmod($file, 0664);

}

function DMtoggleModel() {
    $cm=DMgetCurrentModel();
    $arrayCopy=\Synth\Bootstrap::config("CONNECTORS");

    $nextModel=removeAndReturnNext($arrayCopy,$cm);

    DMsetCurrentModel($nextModel);
    return $nextModel;
}

?>
