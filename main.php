<?php
class papermc_downloads_api_v3{
    // RECOMMENDED is the newest STABLE build, so it counts as stable and above.
    private static $channels = [
        "alpha" => 1,
        "beta" => 2,
        "stable" => 3,
        "recommended" => 4
    ];

    public static function init():void{
        $defaultSettings = array(
            "apiUrl" => "https://fill.papermc.io/v3",
            "libraryDir" => "mcservers" . DIRECTORY_SEPARATOR . "library" . DIRECTORY_SEPARATOR . "papermcv3"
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
        $minChannel = strtolower($minChannel);
        if(!isset(self::$channels[$minChannel])){
            mklog(2, "Invalid minimum channel");
            return null;
        }

        $builds = self::getInfo($project, $version, false);
        if(!is_array($builds)){
            mklog(2, "Failed to get builds info");
            return null;
        }

        $knownBuilds = [];

        foreach($builds as $build){
            if(is_array($build) && isset($build['id']) && is_int($build['id']) && isset($build['channel']) && is_string($build['channel'])){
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
        if(!self::isValidName($project) || !self::isValidName($version)){
            return null;
        }
        // Saved under the name jarPath() looks for, rather than the name the API gives.
        $file = self::libraryPath($project . "-" . $version . "-" . $build . ".jar");
        if($file === null){
            return null;
        }
        if(is_file($file)){
            return $file;
        }

        $buildInfo = self::getInfo($project, $version, $build);
        if(!is_array($buildInfo)){
            mklog(2, "Failed to get build info");
            return null;
        }

        $url = $buildInfo['downloads']['server:default']['url'] ?? null;
        if(!is_string($url)){
            mklog(2, "Failed to get the download url for " . $project . " " . $version . " " . $build);
            return null;
        }

        if(!downloader::downloadFile($url, $file)){
            mklog(2, "Failed to download " . basename($file));
            return null;
        }

        $sha256 = $buildInfo['downloads']['server:default']['checksums']['sha256'] ?? null;
        if(is_string($sha256)){
            if(hash_file('sha256', $file) !== strtolower($sha256)){
                mklog(2, "Checksum of downloaded file " . basename($file) . " did not match the provided checksum");
                unlink($file);
                return null;
            }
        }
        else{
            mklog(2, "Unable to validate " . basename($file) . " checksum");
        }

        return $file;
    }
    public static function jarPath(string $project, string $version, int $build, bool $autoDownload=true):?string{
        if(!self::isValidName($project) || !self::isValidName($version)){
            return null;
        }
        $file = self::libraryPath($project . "-" . $version . "-" . $build . ".jar");
        if($file === null){
            return null;
        }

        if(is_file($file)){
            return $file;
        }

        if(!$autoDownload){
            return null;
        }

        return self::downloadJar($project, $version, $build);
    }
    public static function customJavaInfo(string $project, string $version):?array{
        if(!self::isValidName($project) || !self::isValidName($version)){
            return null;
        }
        $file = self::libraryPath($project . "-" . $version . "-javainfo.json");
        if($file === null){
            return null;
        }

        if(is_file($file)){
            $cached = json::readFile($file);
            if(is_array($cached)){
                return $cached;
            }
            // A damaged cache file: fetch it again below.
        }

        $info = self::getInfo($project, $version);
        if(!is_array($info)){
            mklog(2, "Failed to get version info");
            return null;
        }

        if(!isset($info['version']['java']) || !is_array($info['version']['java'])){
            return null;
        }

        if(!json::writeFile($file, $info['version']['java'], true)){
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

        $apiUrl = rtrim($apiUrl, "/") . "/projects";

        if(is_string($project)){
            if(!self::isValidName($project)){
                return null;
            }
            $apiUrl .= "/" . $project;

            if($version === false){
                $apiUrl .= "/versions";
            }
            elseif(is_string($version)){
                if(!self::isValidName($version)){
                    return null;
                }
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
    /**
     * Builds the path of a file in the library folder, using this platform's separator.
     *
     * @return string|null The path, or null if the libraryDir setting can't be read.
     */
    private static function libraryPath(string $fileName):?string{
        $libraryDir = settings::read("libraryDir");
        if(!is_string($libraryDir)){
            mklog(2, "Failed to read libraryDir setting");
            return null;
        }

        // A setting saved with Windows backslashes, which Linux would treat as part of the file name.
        if(PHP_OS_FAMILY !== 'Windows'){
            $libraryDir = str_replace('\\', '/', $libraryDir);
        }

        return rtrim($libraryDir, '\\/') . DIRECTORY_SEPARATOR . $fileName;
    }
    /**
     * Checks a project or version name is safe to put in a URL and a file name, e.g. "paper" or "1.21.8" or "3.4.0-SNAPSHOT".
     */
    private static function isValidName(string $name):bool{
        if(preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*$/', $name) !== 1 || str_contains($name, '..')){
            mklog(2, "Invalid project or version name: $name");
            return false;
        }
        return true;
    }
}