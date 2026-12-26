<?php

// Version lookup shared by api.php (the Docker tab table) and scripts/worker.php (the nightly run): the installed and
// newest version of every container, and what kind of update lies between them.

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/handlers.php';

const AUH_VERSION_CACHE_FILE  = '/tmp/docker_versions_cache_v9.json';
const AUH_VERSION_CACHE_TTL   = 3600;
const AUH_VERSION_FAILED_TTL  = 600;
const AUH_VERSION_TAG_PATTERN = '/^v?\d+(?:\.\d+)+$/';
const AUH_TAG_LIST_PAGES      = 10; // of up to 1000 tags each
const AUH_TAG_DIGEST_LOOKUPS  = 50;
const AUH_EARLIEST_CREATED    = 946684800; // 2000-01-01: image creation dates before it are placeholders
const AUH_AUTO_UPDATE_TYPES   = ['Build', 'Patch', 'Minor'];

/**
 * @return array{0: string, 1: string, 2: string}
 */
function parseDockerImage(string $imageName): array
{
    $registry = 'registry-1.docker.io';
    $tag      = 'latest';

    if (($pos = strpos($imageName, '@')) !== false) {
        $imageName = substr($imageName, 0, $pos);
    }

    $lastColon = strrpos($imageName, ':');
    if ($lastColon !== false && strpos($imageName, '/', $lastColon) === false) {
        $tag       = substr($imageName, $lastColon + 1);
        $imageName = substr($imageName, 0, $lastColon);
    }

    $parts = explode('/', $imageName);

    if (count($parts) > 1 && (strpos($parts[0], '.') !== false || strpos($parts[0], ':') !== false || $parts[0] === 'localhost')) {
        $registry = array_shift($parts);
    }

    $repository = implode('/', $parts);
    if ($registry === 'registry-1.docker.io' && strpos($repository, '/') === false) {
        $repository = 'library/' . $repository;
    }

    if ($registry === 'lscr.io') {
        $registry = 'ghcr.io';
    }

    return [$registry, $repository, $tag];
}

/**
 * Runs a batch of requests concurrently on a shared multi handle (which keeps connections alive between batches).
 *
 * @param array<string, array<int, mixed>> $requests curl options per request
 * @return array<string, array{body: string, code: int, headerSize: int}> keyed like $requests; body is '' on failure
 */
function curlMultiFetch(CurlMultiHandle $mh, array $requests): array
{
    $handles = [];
    foreach ($requests as $key => $options) {
        $ch = curl_init();
        curl_setopt_array($ch, $options + [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30]);
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
    }

    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0 && curl_multi_select($mh, 1.0) === -1) {
            usleep(10000);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $responses = [];
    foreach ($handles as $key => $ch) {
        $responses[$key] = [
            'body'       => curl_multi_getcontent($ch) ?? '',
            'code'       => curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'headerSize' => curl_getinfo($ch, CURLINFO_HEADER_SIZE),
        ];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }

    return $responses;
}

/**
 * Fetches the OCI labels, environment, creation date and manifest digest of many remote images at once. Each step of
 * the registry flow (auth realm, token, manifest, per-arch manifest, config blob, blob redirect) runs for all images in
 * parallel, so the total time is a handful of round trips instead of growing with the number of images.
 *
 * Images whose labels and environment hold no usable version (auhIsAppVersion()) also get tags: the repository's
 * newest version tags by digest, to tell the version from the digest. So do the images in $needTags, whose installed
 * image holds no usable version: a publisher may only have started labelling with a later release.
 *
 * @param array<string, array{0: string, 1: string, 2: string}> $images   cache key => [registry, repository, tag]
 * @param array<string, true>                                   $needTags cache keys to always look up the tags of
 * @return array<string, array{labels: array<mixed>, env: array<mixed>, created: string, digest: string, tags: array<string, string>, found: bool}>
 *         keyed like $images; found is false when any step of the lookup failed, true when the image config was read
 *         (even without labels)
 */
function fetchRemoteImageInfos(array $images, array $needTags = []): array
{
    $results = [];
    foreach ($images as $key => $_) {
        $results[$key] = ['labels' => [], 'env' => [], 'created' => '', 'digest' => '', 'tags' => [], 'found' => false];
    }
    if ($images === []) {
        return $results;
    }

    // No per-host connection limit: queued requests would burn their timeout while waiting for a free connection
    $mh = curl_multi_init();

    // 1. Get the auth realm from the headers, once per registry
    $probes = [];
    foreach ($images as [$registry]) {
        $probes[$registry] = [CURLOPT_URL => "https://{$registry}/v2/", CURLOPT_HEADER => true, CURLOPT_NOBODY => true];
    }

    $realms = [];
    foreach (curlMultiFetch($mh, $probes) as $registry => $response) {
        if (preg_match('/www-authenticate:\s*Bearer\s+realm="([^"]+)"(?:,\s*service="([^"]+)")?/i', $response['body'], $matches)) {
            $realms[$registry] = [$matches[1], $matches[2] ?? ''];
        } else {
            // Fall back directly to the registry token endpoint if the header realm wasn't parsed (like GHCR)
            $realms[$registry] = ["https://{$registry}/token", $registry];
        }
    }

    // 2. Get a pull token, once per repository
    $tokenRequests = [];
    foreach ($images as [$registry, $repository]) {
        [$realm, $service]                          = $realms[$registry];
        $tokenRequests["{$registry}/{$repository}"] = [
            CURLOPT_URL => $service ? "{$realm}?service={$service}&scope=repository:{$repository}:pull" : "{$realm}?scope=repository:{$repository}:pull",
        ];
    }

    $tokens = [];
    foreach (curlMultiFetch($mh, $tokenRequests) as $tokenKey => $response) {
        $authJson = json_decode($response['body'], true);
        $token    = '';
        if (is_array($authJson)) {
            if (is_string($authJson['token'] ?? null)) {
                $token = $authJson['token'];
            } elseif (is_string($authJson['access_token'] ?? null)) {
                $token = $authJson['access_token'];
            }
        }
        $tokens[$tokenKey] = $token;
    }

    $manifestOptions = function (string $key, string $reference) use ($images, $tokens): array {
        [$registry, $repository] = $images[$key];

        return [
            CURLOPT_URL        => "https://{$registry}/v2/{$repository}/manifests/{$reference}",
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$tokens["{$registry}/{$repository}"]}",
                "Accept: application/vnd.docker.distribution.manifest.v2+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.index.v1+json",
            ],
        ];
    };

    $configDigestOf = function (string $body): string {
        $manifest = json_decode($body, true);
        $config   = is_array($manifest) && is_array($manifest['config'] ?? null) ? $manifest['config'] : [];

        return is_string($config['digest'] ?? null) ? $config['digest'] : '';
    };

    // 3. Fetch the manifests
    $manifestRequests = [];
    foreach ($images as $key => [, , $tag]) {
        $manifestRequests[$key] = $manifestOptions($key, $tag);
    }

    $configDigests      = [];
    $subManifestRequest = [];
    $manifestDigests    = [];
    foreach (curlMultiFetch($mh, $manifestRequests) as $key => $response) {
        $manifest = json_decode($response['body'], true);
        if ( ! is_array($manifest) || $response['code'] < 200 || $response['code'] >= 300) {
            continue;
        }

        // The digest of the manifest (list) the tag points to, as `docker pull` records it in the image's RepoDigests
        $manifestDigests[$key] = 'sha256:' . hash('sha256', $response['body']);

        if ( ! isset($manifest['manifests']) || ! is_array($manifest['manifests'])) {
            $configDigests[$key] = $configDigestOf($response['body']);
            continue;
        }

        // Multi-arch manifest list: find amd64 for Unraid
        foreach ($manifest['manifests'] as $m) {
            if ( ! is_array($m)) {
                continue;
            }
            $platform = is_array($m['platform'] ?? null) ? $m['platform'] : [];
            if (($platform['architecture'] ?? null) === 'amd64') {
                $digest = is_string($m['digest'] ?? null) ? $m['digest'] : '';
                if ($digest !== '') {
                    $subManifestRequest[$key] = $manifestOptions($key, $digest);
                }
                break;
            }
        }
    }

    // 4. Fetch the amd64 manifests of multi-arch images
    foreach (curlMultiFetch($mh, $subManifestRequest) as $key => $response) {
        $configDigests[$key] = $configDigestOf($response['body']);
    }

    // 5. Fetch the config blobs
    $blobRequests = [];
    foreach (array_filter($configDigests) as $key => $configDigest) {
        [$registry, $repository] = $images[$key];
        $blobRequests[$key]      = [
            CURLOPT_URL            => "https://{$registry}/v2/{$repository}/blobs/{$configDigest}",
            CURLOPT_HEADER         => true,
            CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$tokens["{$registry}/{$repository}"]}"],
            CURLOPT_FOLLOWLOCATION => false,
        ];
    }

    // Only 2xx bodies are kept: registry errors (401, 404, 429, ...) are JSON too and would pass for a config
    $configBodies     = [];
    $redirectRequests = [];
    foreach (curlMultiFetch($mh, $blobRequests) as $key => $response) {
        $headerStr = substr($response['body'], 0, $response['headerSize']);

        if ($response['code'] >= 200 && $response['code'] < 300) {
            $configBodies[$key] = substr($response['body'], $response['headerSize']);
        } elseif ($response['code'] >= 300 && $response['code'] < 400 && preg_match('/^Location:\s*(.+)$/mi', $headerStr, $matches)) {
            $redirectRequests[$key] = [CURLOPT_URL => trim($matches[1]), CURLOPT_FOLLOWLOCATION => true];
        }
    }

    // 6. Follow blob redirects (usually to a CDN) without forwarding the registry token
    foreach (curlMultiFetch($mh, $redirectRequests) as $key => $response) {
        if ($response['code'] >= 200 && $response['code'] < 300) {
            $configBodies[$key] = $response['body'];
        }
    }

    foreach ($configBodies as $key => $body) {
        $configData = json_decode($body, true);
        if ( ! is_array($configData)) {
            continue;
        }

        $configBlock   = is_array($configData['config'] ?? null) ? $configData['config'] : [];
        $results[$key] = [
            'labels'  => is_array($configBlock['Labels'] ?? null) ? $configBlock['Labels'] : [],
            'env'     => is_array($configBlock['Env'] ?? null) ? $configBlock['Env'] : [],
            'created' => is_string($configData['created'] ?? null) ? $configData['created'] : '',
            'digest'  => $manifestDigests[$key] ?? '',
            'tags'    => [],
            'found'   => true,
        ];
    }

    // 7. Without a usable version in the remote or installed image, find it from the version tags that point to the same
    // digest. Docker Hub lists tags with their digest; other registries only list tag names.
    $hubRequests  = [];
    $listRequests = [];
    foreach ($results as $key => $result) {
        [$registry, $repository] = $images[$key];
        $hasVersion              = auhIsAppVersion(extractVersionFromLabels($result['labels'], $result['env']));
        if ( ! $result['found'] || ($hasVersion && ! isset($needTags[$key]))) {
            continue;
        }
        if ($registry === 'registry-1.docker.io') {
            $hubRequests[$key] = [CURLOPT_URL => "https://hub.docker.com/v2/repositories/{$repository}/tags?page_size=100"];
        } else {
            $listRequests[$key] = [
                CURLOPT_URL        => "https://{$registry}/v2/{$repository}/tags/list?n=1000",
                CURLOPT_HEADER     => true,
                CURLOPT_HTTPHEADER => ["Authorization: Bearer {$tokens["{$registry}/{$repository}"]}"],
            ];
        }
    }

    foreach (curlMultiFetch($mh, $hubRequests) as $key => $response) {
        $tagData = json_decode($response['body'], true);
        foreach (is_array($tagData) && is_array($tagData['results'] ?? null) ? $tagData['results'] : [] as $tag) {
            $name   = is_array($tag) && is_string($tag['name'] ?? null) ? $tag['name'] : '';
            $digest = is_array($tag) && is_string($tag['digest'] ?? null) ? $tag['digest'] : '';
            if (isset($results[$key])) {
                $results[$key]['tags'] = auhAddVersionTag($results[$key]['tags'], $name, $digest);
            }
        }
    }

    // 8. Other registries: list all tag names (GHCR puts the newest last), following the pagination links
    $tagNames = [];
    for ($page = 0; $page < AUH_TAG_LIST_PAGES && $listRequests !== []; $page++) {
        $nextRequests = [];
        foreach (curlMultiFetch($mh, $listRequests) as $key => $response) {
            $tagData = json_decode(substr($response['body'], $response['headerSize']), true);
            foreach (is_array($tagData) && is_array($tagData['tags'] ?? null) ? $tagData['tags'] : [] as $name) {
                if (is_string($name) && preg_match(AUH_VERSION_TAG_PATTERN, $name)) {
                    $tagNames[$key][] = $name;
                }
            }
            // Only relative links: the token must not go to another host
            $headerStr = substr($response['body'], 0, $response['headerSize']);
            if (preg_match('/^link:\s*<(\/[^\/>][^>]*)>;\s*rel="?next/mi', $headerStr, $matches)) {
                $nextRequests[$key] = [CURLOPT_URL => "https://{$images[$key][0]}{$matches[1]}"] + $listRequests[$key];
            }
        }
        $listRequests = $nextRequests;
    }

    // 9. Ask for the digests of the highest version tags
    $digestRequests = [];
    $digestTags     = [];
    foreach ($tagNames as $key => $names) {
        usort($names, fn (string $a, string $b): int => version_compare(ltrim($b, 'v'), ltrim($a, 'v')));
        foreach (array_slice($names, 0, AUH_TAG_DIGEST_LOOKUPS) as $name) {
            $digestRequests["{$key} {$name}"] = $manifestOptions($key, $name) + [CURLOPT_HEADER => true, CURLOPT_NOBODY => true];
            $digestTags["{$key} {$name}"]     = [$key, $name];
        }
    }

    foreach (curlMultiFetch($mh, $digestRequests) as $requestKey => $response) {
        [$key, $name] = $digestTags[$requestKey];
        if ($response['code'] === 200 && isset($results[$key]) && preg_match('/^docker-content-digest:\s*(sha256:[0-9a-f]+)/mi', $response['body'], $matches)) {
            $results[$key]['tags'] = auhAddVersionTag($results[$key]['tags'], $name, $matches[1]);
        }
    }

    curl_multi_close($mh);

    return $results;
}

/**
 * Adds a tag to the versions by digest if it is a plain version tag (1.2.3, v1.2). Of the tags on one digest, the most
 * specific one is kept (1.2.3 over 1.2).
 *
 * @param array<string, string> $tags version by digest
 * @return array<string, string>
 */
function auhAddVersionTag(array $tags, string $name, string $digest): array
{
    $version = ltrim($name, 'v');
    if ($digest !== '' && preg_match(AUH_VERSION_TAG_PATTERN, $name) && strlen($version) > strlen($tags[$digest] ?? '')) {
        $tags[$digest] = $version;
    }
    return $tags;
}

/**
 * Whole days (by calendar date) since the image was created, or null when the date is missing, unreadable or
 * implausible: reproducible builds (Nix, ko, distroless, SOURCE_DATE_EPOCH) set it to 1970-01-01, which would make
 * every release look old enough for an automatic update.
 */
function auhDaysSince(string $createdDate): ?int
{
    $createdTs = $createdDate === '' ? false : strtotime($createdDate);
    if ($createdTs === false || $createdTs < AUH_EARLIEST_CREATED || $createdTs > time() + 86400) {
        return null;
    }
    return max(0, (int)floor(time() / 86400) - (int)floor($createdTs / 86400));
}

function formatDaysAgo(?int $days): string
{
    if ($days === null) {
        return "";
    }
    if ($days === 0) {
        return "Today";
    }
    if ($days === 1) {
        return "1 day ago";
    }
    return "{$days} days ago";
}

function compareVersions(string $local, string $remote): string
{
    if ($local === $remote || $local === "Unknown" || $remote === "Unknown") {
        return "";
    }

    $localParts  = explode('-', $local);
    $remoteParts = explode('-', $remote);
    $localBase   = $localParts[0];
    $remoteBase  = $remoteParts[0];

    // Compare every numeric part: major, minor, patch, then any further parts (like 1.2.3.4567) as a build
    if (preg_match('/^\d+(?:\.\d+)+/', $localBase, $lMatch) && preg_match('/^\d+(?:\.\d+)+/', $remoteBase, $rMatch)) {
        $lNumbers = array_map('intval', explode('.', $lMatch[0]));
        $rNumbers = array_map('intval', explode('.', $rMatch[0]));
        $levels   = ["Major", "Minor", "Patch"];
        for ($i = 0; $i < max(count($lNumbers), count($rNumbers), 3); $i++) {
            $l = $lNumbers[$i] ?? 0;
            $r = $rNumbers[$i] ?? 0;
            if ($r !== $l) {
                return $r > $l ? ($levels[$i] ?? "Build") : "";
            }
        }
    }

    if ($localBase === $remoteBase && auhIsAppVersion($localBase) && count($localParts) > 1 && count($remoteParts) > 1) {
        preg_match('/\d+$/', $localParts[1], $lBuildMatch);
        preg_match('/\d+$/', $remoteParts[1], $rBuildMatch);
        $lBuild = isset($lBuildMatch[0]) ? (int)$lBuildMatch[0] : 0;
        $rBuild = isset($rBuildMatch[0]) ? (int)$rBuildMatch[0] : 0;

        if ($rBuild > $lBuild) {
            return "Build";
        }
        if ($rBuild < $lBuild) {
            return "";
        }

        if ($localParts[1] !== $remoteParts[1] && $lBuild === 0 && $rBuild === 0) {
            return "Build";
        }
    }

    return "Update Available";
}

/**
 * Corrects the version comparison with the image digests, when both are known: the local image is up to date when it
 * was pulled from the digest the tag points to now, and outdated otherwise, even when the versions don't show it
 * (no version, the same version rebuilt, or a build counter that started over, like LinuxServer's ls99 -> ls10).
 * Only a real version that stayed the same makes it a build: two images both labelled "main" can differ by anything.
 *
 * @param list<string> $localDigests digests from the local image's RepoDigests
 */
function applyDigestCheck(string $updateType, string $local, string $remote, string $remoteDigest, array $localDigests): string
{
    if ($remoteDigest === '' || $localDigests === []) {
        return $updateType;
    }
    if (in_array($remoteDigest, $localDigests, true)) {
        return "";
    }
    if ($updateType !== "") {
        return $updateType;
    }
    if (auhIsAppVersion($local) && auhIsAppVersion($remote) && explode('-', $local)[0] === explode('-', $remote)[0]) {
        return "Build";
    }
    return "Update Available";
}

/**
 * Cached remote image info, minus entries that expired: an hour after a successful lookup, 10 minutes after a failed
 * one.
 *
 * @return array<string, array<mixed>>
 */
function auhLoadVersionCache(): array
{
    $cache = [];
    if ( ! file_exists(AUH_VERSION_CACHE_FILE)) {
        return $cache;
    }
    $cacheRaw     = file_get_contents(AUH_VERSION_CACHE_FILE);
    $cacheDecoded = is_string($cacheRaw) ? json_decode($cacheRaw, true) : null;
    foreach (is_array($cacheDecoded) ? $cacheDecoded : [] as $cacheKey => $entry) {
        if ( ! is_array($entry) || ! is_int($entry['fetched'] ?? null)) {
            continue;
        }
        $ttl = ($entry['found'] ?? false) === true ? AUH_VERSION_CACHE_TTL : AUH_VERSION_FAILED_TTL;
        if (time() - $entry['fetched'] < $ttl) {
            $cache[(string)$cacheKey] = $entry;
        }
    }
    return $cache;
}

/**
 * The installed and newest version of every container, in Unraid's start order (unknown containers last, by name).
 * With $fresh, every image is looked up again instead of taken from the cache (the nightly run decides on it).
 *
 * @return list<VersionRow>
 */
function auhVersionRows(bool $fresh = false): array
{
    $cache = $fresh ? [] : auhLoadVersionCache();

    $psOutput     = shell_exec("docker ps -aq");
    $containerIds = is_string($psOutput) ? trim($psOutput) : '';
    if ($containerIds === '') {
        return [];
    }

    $inspectOutput = shell_exec("docker inspect " . str_replace("\n", " ", $containerIds));
    $containers    = is_string($inspectOutput) ? json_decode($inspectOutput, true) : null;
    if ( ! is_array($containers)) {
        return [];
    }
    $containers = array_filter($containers, 'is_array');

    // Look up every image that isn't cached in one parallel batch. An entry cached without the tags is looked up again
    // when an installed image turns out to need them.
    $uncached = [];
    $needTags = [];
    foreach ($containers as $c) {
        $config = is_array($c['Config'] ?? null) ? $c['Config'] : [];
        $labels = is_array($config['Labels'] ?? null) ? $config['Labels'] : [];
        $env    = is_array($config['Env'] ?? null) ? $config['Env'] : [];
        $image  = parseDockerImage(is_string($config['Image'] ?? null) ? $config['Image'] : '');

        $cacheKey = "{$image[0]}/{$image[1]}:{$image[2]}";
        $entry    = $cache[$cacheKey] ?? null;
        if ( ! auhIsAppVersion(extractVersionFromLabels($labels, $env))) {
            $needTags[$cacheKey] = true;
        }
        if ( ! is_array($entry) || (isset($needTags[$cacheKey]) && ($entry['tagged'] ?? false) !== true)) {
            $uncached[$cacheKey] = $image;
        }
    }

    foreach (fetchRemoteImageInfos($uncached, $needTags) as $cacheKey => $remoteInfo) {
        $cache[$cacheKey] = $remoteInfo + ['fetched' => time(), 'tagged' => isset($needTags[$cacheKey])];
    }

    // The registry digests each local image was pulled by, from one `docker image inspect` of all of them
    $imageIds = [];
    foreach ($containers as $c) {
        if (is_string($c['Image'] ?? null) && preg_match('/^sha256:[0-9a-f]+$/', $c['Image'])) {
            $imageIds[$c['Image']] = true;
        }
    }
    $localDigests = [];
    $imageOutput  = $imageIds === [] ? null : shell_exec('docker image inspect ' . implode(' ', array_keys($imageIds)) . ' 2>/dev/null');
    $imageInfos   = is_string($imageOutput) ? json_decode($imageOutput, true) : null;
    foreach (is_array($imageInfos) ? $imageInfos : [] as $imageInfo) {
        if ( ! is_array($imageInfo) || ! is_string($imageInfo['Id'] ?? null)) {
            continue;
        }
        $digests = [];
        foreach (is_array($imageInfo['RepoDigests'] ?? null) ? $imageInfo['RepoDigests'] : [] as $repoDigest) {
            if (is_string($repoDigest) && ($at = strrpos($repoDigest, '@')) !== false) {
                $digests[] = substr($repoDigest, $at + 1);
            }
        }
        $localDigests[$imageInfo['Id']] = $digests;
    }

    $results = [];
    foreach ($containers as $c) {
        $config      = is_array($c['Config'] ?? null) ? $c['Config'] : [];
        $state       = is_array($c['State'] ?? null) ? $c['State'] : [];
        $name        = is_string($c['Name'] ?? null) ? ltrim($c['Name'], '/') : '';
        $image       = is_string($config['Image'] ?? null) ? $config['Image'] : '';
        $localLabels = is_array($config['Labels'] ?? null) ? $config['Labels'] : [];
        $localEnv    = is_array($config['Env'] ?? null) ? $config['Env'] : [];
        $digests     = $localDigests[is_string($c['Image'] ?? null) ? $c['Image'] : ''] ?? [];

        $localVersion                      = extractVersionFromLabels($localLabels, $localEnv);
        list($registry, $repository, $tag) = parseDockerImage($image);

        $releaseNotes = $localLabels['org.opencontainers.image.documentation']
            ?? $localLabels['org.opencontainers.image.url']
            ?? "";
        if ( ! is_string($releaseNotes)) {
            $releaseNotes = "";
        }

        if (strpos($repository, 'linuxserver/') === 0 && empty($releaseNotes)) {
            $repoParts = explode('/', $repository);
            if (isset($repoParts[1])) {
                $appName      = $repoParts[1];
                $releaseNotes = "https://github.com/linuxserver/docker-{$appName}/releases";
            }
        }

        $cachedEntry = $cache["{$registry}/{$repository}:{$tag}"] ?? null;
        $remoteInfo  = [
            'labels'  => is_array($cachedEntry) && is_array($cachedEntry['labels'] ?? null) ? $cachedEntry['labels'] : [],
            'env'     => is_array($cachedEntry) && is_array($cachedEntry['env'] ?? null) ? $cachedEntry['env'] : [],
            'created' => is_array($cachedEntry) && is_string($cachedEntry['created'] ?? null) ? $cachedEntry['created'] : '',
            'digest'  => is_array($cachedEntry) && is_string($cachedEntry['digest'] ?? null) ? $cachedEntry['digest'] : '',
            'tags'    => is_array($cachedEntry) && is_array($cachedEntry['tags'] ?? null) ? $cachedEntry['tags'] : [],
        ];

        $remoteVersion = extractVersionFromLabels($remoteInfo['labels'], $remoteInfo['env']);

        // Images without a usable version: take it from the version tag that points to the image's digest
        $tagVersions = array_filter($remoteInfo['tags'], 'is_string');
        if ( ! auhIsAppVersion($remoteVersion)) {
            $remoteVersion = $tagVersions[$remoteInfo['digest']] ?? $remoteVersion;
        }
        if ( ! auhIsAppVersion($localVersion)) {
            foreach ($digests as $digest) {
                if (isset($tagVersions[$digest])) {
                    $localVersion = $tagVersions[$digest];
                    break;
                }
            }
        }

        // A branch or base image version can't be compared with a real version (24.04 -> 9.3.10 is no downgrade)
        if (auhIsAppVersion($localVersion) !== auhIsAppVersion($remoteVersion)) {
            $localVersion  = auhIsAppVersion($localVersion) ? $localVersion : "Unknown";
            $remoteVersion = auhIsAppVersion($remoteVersion) ? $remoteVersion : "Unknown";
        }

        $updateType   = compareVersions($localVersion, $remoteVersion);
        $updateType   = applyDigestCheck($updateType, $localVersion, $remoteVersion, $remoteInfo['digest'], $digests);
        $releasedDays = auhDaysSince($remoteInfo['created']);

        $results[] = [
            'name'            => $name,
            'image'           => $image,
            'current_version' => $localVersion,
            'newest_version'  => $remoteVersion,
            'update_type'     => $updateType,
            'release_notes'   => $releaseNotes,
            'released'        => formatDaysAgo($releasedDays),
            'released_days'   => $releasedDays,
            'remote_digest'   => $remoteInfo['digest'],
            'running'         => ($state['Running'] ?? false) === true,
            'managed'         => auhHasUserTemplate($name),
            'update_note'     => auhHandlerFor($c)->updateNote(),
        ];
    }

    // Expired entries were dropped on load, so writing also prunes them from the file
    if ($uncached !== []) {
        file_put_contents(AUH_VERSION_CACHE_FILE, json_encode($cache));
    }

    // Same order as Unraid's Docker tab (the start order); unknown containers go last, by name
    $order = auhContainerOrder();
    usort($results, fn (array $a, array $b): int => [$order[$a['name']] ?? PHP_INT_MAX, $a['name']] <=> [$order[$b['name']] ?? PHP_INT_MAX, $b['name']]);

    return $results;
}

/**
 * Whether the nightly run would update the container, ignoring the weekday: eligible when it would, else how many
 * days the update still has to wait (the minimum age for its update type minus the days since its release), or else
 * why it is never updated automatically. Nothing applies without an update.
 *
 * @param VersionRow            $row
 * @param array<string, string> $config
 * @return array{eligible: bool, wait: int, reason: string}
 */
function auhAutoUpdateStatus(array $row, array $config): array
{
    $status = ['eligible' => false, 'wait' => 0, 'reason' => ''];
    $type   = $row['update_type'];
    $reason = match (true) {
        $type === ''                                                               => 'no update',
        in_array($row['name'], auhConfigList($config['auto_exclude'] ?? ''), true) => 'excluded in Settings',
        ! $row['running']                                                          => 'container is stopped',
        ! $row['managed']                                                          => 'not managed by Unraid Docker templates',
        $type === 'Major'                                                          => 'major update',
        ! in_array($type, AUH_AUTO_UPDATE_TYPES, true)                             => "versions can't be compared",
        $row['released_days'] === null                                             => 'release date unknown',
        default                                                                    => '',
    };
    if ($reason !== '') {
        $status['reason'] = $reason;
        return $status;
    }

    $minimum            = max(0, (int)($config['auto_min_days_' . strtolower($type)] ?? '0'));
    $status['wait']     = max(0, $minimum - (int)$row['released_days']);
    $status['eligible'] = $status['wait'] === 0;
    return $status;
}

/**
 * The manifest digest the image's tag points to in its registry right now (never cached), or '' when the lookup failed.
 */
function auhRemoteDigest(string $image): string
{
    $parsed = parseDockerImage($image);
    return fetchRemoteImageInfos(['image' => $parsed])['image']['digest'] ?? '';
}

/**
 * Whether the nightly run installs updates on the weekday of $time (backups run every night).
 *
 * @param array<string, string> $config
 */
function auhIsUpdateDay(array $config, int $time): bool
{
    return in_array(date('w', $time), auhConfigList($config['auto_update_days'] ?? ''), true);
}

/**
 * The time cron starts the nightly run (03:00), $days calendar days from today.
 */
function auhNightlyTime(int $days): int
{
    return (int)mktime(3, 0, 0, (int)date('n'), (int)date('j') + $days);
}

/**
 * Whether the next nightly run is today (0) or tomorrow (1). It starts at a random time between 03:00 and 06:00, so
 * in those hours it's still today's as long as no nightly job was queued.
 */
function auhDaysUntilNextRun(): int
{
    $start = auhNightlyTime(0);
    if (time() < $start) {
        return 0;
    }
    if (time() >= $start + 3 * 3600) {
        return 1;
    }
    foreach (auhReadJobs() as $job) {
        if ($job['mode'] === AUH_MODE_NIGHTLY && $job['created'] >= $start) {
            return 1;
        }
    }
    return 0;
}

/**
 * How many nights after the next nightly run ($nextRun days from today) an update is installed: on the first update
 * day by which it waited $wait more days. 0 is the next run itself; null when no update days are set.
 *
 * @param array<string, string> $config
 */
function auhNightsUntilUpdate(int $wait, array $config, int $nextRun): ?int
{
    // Days since release are counted in UTC days (auhDaysSince()), so the wait is too
    $today = (int)floor(time() / 86400);
    for ($night = 0; $night <= $wait + 8; $night++) {
        $time = auhNightlyTime($nextRun + $night);
        if (max(0, (int)floor($time / 86400) - $today) >= $wait && auhIsUpdateDay($config, $time)) {
            return $night;
        }
    }
    return null;
}
