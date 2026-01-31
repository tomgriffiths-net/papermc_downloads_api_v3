<?php
class papermc_downloads_api_v3{
    private static $channels = [
        "alpha" => 1,
        "beta" => 2,
        "stable" => 3
    ];

    public static function init():void{
        $defaultSettings = array(
            "apiUrl" => "https://fill.papermc.io/v3",
            "libraryDir" => "mcservers\\library\\papermcv3"
        );

        foreach($defaultSettings as $settingName => $settingValue){
            settings::set($settingName, $settingValue, false);
        }
    }
    public static function setSetting(string $settingName, mixed $settingValue, bool $overwrite):bool{
        return settings::set($settingName,$settingValue,$overwrite);
    }

    public static function listProjects():?array{
        $projects = self::getInfo();
        if(!is_array($projects) || !isset($projects['projects']) || !is_array($projects['projects'])){
            mklog(2, "Failed to get projects info");
            return null;
        }

        $knownProjects = [];

        foreach($projects['projects'] as $project){
            if(is_array($project) && isset($project['project']) && is_array($project['project']) && isset($project['project']['id']) && is_string($project['project']['id'])){
                $knownProjects[] = $project['project']['id'];
            }
        }

        return $knownProjects;
    }
    public static function listVersions(string $project):?array{
        $projectInto = self::getInfo($project);
        if(!is_array($projectInto) || !isset($projectInto['versions']) || !is_array($projectInto['versions'])){
            mklog(2, "Failed to get versions info");
            return null;
        }

        $knownVersions = [];

        foreach($projectInto['versions'] as $major => $subVersions){
            if(is_array($subVersions)){
                foreach($subVersions as $version){
                    if(is_string($version)){
                        $knownVersions[] = $version;
                    }
                }
            }
        }

        return $knownVersions;
    }
    public static function listBuilds(string $project, string $version, string $minChannel="stable"):?array{
        $builds = self::getInfo($project, $version, false);
        if(!is_array($builds)){
            mklog(2, "Failed to get builds info");
            return null;
        }

        $minChannel = strtolower($minChannel);
        if(!isset(self::$channels[$minChannel])){
            mklog(2, "Invalid minimum channel");
            return null;
        }

        $knownBuilds = [];

        foreach($builds as $build){
            if(isset($build['id']) && is_int($build['id']) && isset($build['channel']) && is_string($build['channel'])){
                $currentChannel = strtolower($build['channel']);
                if(isset(self::$channels[$currentChannel])){
                    if(self::$channels[$currentChannel] >= self::$channels[$minChannel]){
                        $knownBuilds[] = $build['id'];
                    }
                }
            }
        }

        return $knownBuilds;
    }
    public static function downloadJar(string $project, string $version, int $build):?string{
        $buildInfo = self::getInfo($project, $version, $build);
        if(!is_array($buildInfo)){
            mklog(2, "Failed to get build info");
            return null;
        }

        foreach(["url", "name"] as $thing){
            if(!isset($buildInfo['downloads']['server:default'][$thing]) || !is_string($buildInfo['downloads']['server:default'][$thing])){
                mklog(2, "Failed to get " . $thing . " for " . $project . " " . $version . " " . $build);
                return null;
            }
            $$thing = $buildInfo['downloads']['server:default'][$thing];
        }

        $libraryDir = settings::read("libraryDir");
        if(!is_string($libraryDir)){
            mklog(2, "Failed to read libraryDir setting");
            return null;
        }

        $file = $libraryDir . "\\" . $name;

        if(!downloader::downloadFile($url, $file)){
            mklog(2, "Failed to download file " . $name);
            return null;
        }

        if(isset($buildInfo['downloads']['server:default']['checksums']['sha256']) && is_string($buildInfo['downloads']['server:default']['checksums']['sha256'])){
            if(hash_file('sha256', $file) !== $buildInfo['downloads']['server:default']['checksums']['sha256']){
                mklog(2, "Checksum of downloaded file " . $name . " did not match the provided checksum");
                unlink($file);
                return null;
            }
        }
        else{
            mklog(2, "Unable to validate " . $name . " checksum");
        }

        return $file;
    }
    public static function jarPath(string $project, string $version, int $build, bool $autoDownload=true):?string{
        $libraryDir = settings::read("libraryDir");
        if(!is_string($libraryDir)){
            mklog(2, "Failed to read libraryDir setting");
            return null;
        }

        $file = $libraryDir . "\\" . $project . "-" . $version . "-" . $build . ".jar";
        if(is_file($file)){
            return $file;
        }

        if(!$autoDownload){
            return null;
        }

        return self::downloadJar($project, $version, $build);
    }
    public static function customJavaInfo(string $project, string $version):?array{
        $libraryDir = settings::read("libraryDir");
        if(!is_string($libraryDir)){
            mklog(2, "Failed to read libraryDir setting");
            return null;
        }

        $file = $libraryDir . "\\" . $project . "-" . $version . "-javainfo.json";

        if(is_file($file)){
            return json::readFile($file);
        }

        $info = self::getInfo($project, $version);
        if(!is_array($info)){
            mklog(2, "Failed to get version info");
            return null;
        }

        if(!isset($info['version']['java']) || !is_array($info['version']['java'])){
            return null;
        }

        if(!json::writeFile($file, $info['version']['java'])){
            mklog(2, "Failed to write java version info cache file");
        }

        return $info['version']['java'];
    }
    public static function getInfo(?string $project=null, null|string|false $version=null, null|int|false $build=null):?array{
        $apiUrl = settings::read("apiUrl");
        if(!is_string($apiUrl)){
            mklog(2, "Failed to read apiUrl setting");
            return null;
        }

        $apiUrl .= "/projects";

        if(is_string($project)){
            $apiUrl .= "/" . $project;

            if($version === false){
                $apiUrl .= "/versions";
            }
            elseif(is_string($version)){
                $apiUrl .= "/versions/" . $version;

                if($build === false){
                    $apiUrl .= "/builds";
                }
                elseif(is_int($build)){
                    if($build < 0){
                        return null;
                    }

                    $apiUrl .= "/builds/" . $build;
                }
            }
        }

        $info = json::readFile($apiUrl);
        if(!is_array($info)){
            mklog(2, "Failed to contact api");
            return null;
        }

        return $info;
    }
}