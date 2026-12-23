<?php

declare(strict_types=1);

namespace KaufmannDigital\MCP\Tool;

use KaufmannDigital\MCP\Utility\UrlImportGuard;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\Tag;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Media\Domain\Repository\TagRepository;
use Neos\Media\Domain\Strategy\AssetModelMappingStrategyInterface;
use Neos\Utility\MediaTypes;

/**
 * @Flow\Scope("singleton")
 */
class UploadAssetTool implements ToolInterface
{
    /**
     * @Flow\Inject
     * @var ResourceManager
     */
    protected $resourceManager;

    /**
     * @Flow\Inject
     * @var AssetRepository
     */
    protected $assetRepository;

    /**
     * @Flow\Inject
     * @var TagRepository
     */
    protected $tagRepository;

    /**
     * @Flow\Inject
     * @var AssetModelMappingStrategyInterface
     */
    protected $assetModelMappingStrategy;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var UrlImportGuard
     */
    protected $urlImportGuard;

    /**
     * @Flow\InjectConfiguration(path="localImportBasePath")
     * @var string
     */
    protected $localImportBasePath;

    public function getDefinition(): array
    {
        return [
            'name' => 'upload_asset',
            'description' => 'Import a file into the Neos media library from a public http(s) URL or a local absolute path below the configured import directory (e.g. /var/www/html/Data/MCP-Import/file.jpg). Other URL schemes and URLs pointing to internal network addresses are rejected. Optionally assigns a tag.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string', 'description' => 'Public http(s) URL or absolute local path below the import directory (e.g. /var/www/html/Data/MCP-Import/file.jpg) of the file to import'],
                    'filename' => ['type' => 'string', 'description' => 'Original filename including extension (e.g. fm_01.pdf) — required when using a local path; for URLs the file name of the URL path is used by default'],
                    'title' => ['type' => 'string', 'description' => 'Title/label for the asset in the media library (optional)'],
                    'caption' => ['type' => 'string', 'description' => 'Caption/description text for the asset (optional)'],
                    'copyrightNotice' => ['type' => 'string', 'description' => 'Copyright notice for the asset, e.g. the photographer name (optional)'],
                    'tag' => ['type' => 'string', 'description' => 'Tag label to assign to the asset (created if it does not exist, optional)'],
                ],
                'required' => ['url'],
            ],
        ];
    }

    public function execute(array $args): array
    {
        $url = $args['url'] ?? null;
        if (empty($url)) {
            return [['type' => 'text', 'text' => 'Error: url is required']];
        }

        $title = $args['title'] ?? null;
        $caption = $args['caption'] ?? null;
        $copyrightNotice = $args['copyrightNotice'] ?? null;
        $filename = $args['filename'] ?? null;
        $tagLabel = $args['tag'] ?? null;

        /** @var \Neos\Flow\Security\Context $securityContext */
        $securityContext = \Neos\Flow\Core\Bootstrap::$staticObjectManager->get(\Neos\Flow\Security\Context::class);

        $asset = null;
        $error = null;

        $securityContext->withoutAuthorizationChecks(function () use ($url, $title, $caption, $copyrightNotice, $filename, $tagLabel, &$asset, &$error) {
            try {
                if (str_starts_with($url, '/')) {
                    // Resolve base path for local file access restriction
                    $basePath = $this->localImportBasePath;
                    if (!str_starts_with($basePath, '/')) {
                        $basePath = FLOW_PATH_ROOT . $basePath;
                    }
                    $realBasePath = realpath($basePath);
                    if ($realBasePath === false) {
                        $error = 'Local import base path does not exist or is not accessible: ' . $basePath;
                        return;
                    }
                    $realBasePath = rtrim($realBasePath, '/') . '/';

                    // Resolve the parent directory of the requested file (handles symlinks)
                    // and append only the basename — this avoids realpath() failing on
                    // filenames with non-ASCII characters while still preventing traversal.
                    $parentDir = realpath(dirname($url));
                    if ($parentDir === false) {
                        $error = 'Directory does not exist: ' . dirname($url);
                        return;
                    }
                    $resolvedPath = rtrim($parentDir, '/') . '/' . basename($url);

                    if (!str_starts_with(rtrim($parentDir, '/') . '/', $realBasePath)) {
                        $error = 'Local file access is restricted to: ' . rtrim($realBasePath, '/');
                        return;
                    }

                    // Handle Unicode normalization differences (NFC vs NFD) in filenames
                    if (!file_exists($resolvedPath) && class_exists('Normalizer')) {
                        foreach ([\Normalizer::FORM_C, \Normalizer::FORM_D] as $form) {
                            $candidate = rtrim($parentDir, '/') . '/' . \Normalizer::normalize(basename($url), $form);
                            if (file_exists($candidate)) {
                                $resolvedPath = $candidate;
                                break;
                            }
                        }
                    }

                    // The parent directory is resolved above, but the file itself may be a symlink pointing
                    // outside of the import directory
                    if (is_link($resolvedPath)) {
                        $linkTarget = realpath($resolvedPath);
                        if ($linkTarget === false || !str_starts_with($linkTarget, $realBasePath)) {
                            $error = 'Local file access is restricted to: ' . rtrim($realBasePath, '/');
                            return;
                        }
                    }
                    if (!is_file($resolvedPath)) {
                        $error = 'File does not exist or is not a regular file: ' . $resolvedPath;
                        return;
                    }

                    $ext = pathinfo($resolvedPath, PATHINFO_EXTENSION);
                    $tempPath = sys_get_temp_dir() . '/' . uniqid('mcp_asset_') . ($ext !== '' ? '.' . $ext : '');
                    if (!copy($resolvedPath, $tempPath)) {
                        $error = 'Failed to read local file: ' . $resolvedPath;
                        return;
                    }
                    try {
                        $resource = $this->resourceManager->importResource($tempPath);
                    } finally {
                        if (is_file($tempPath)) {
                            unlink($tempPath);
                        }
                    }
                } else {
                    // Remote import: only http(s), no internal addresses, redirects validated per hop (see UrlImportGuard)
                    $urlFilename = rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
                    $ext = (string)preg_replace('/[^A-Za-z0-9]/', '', pathinfo($filename ?? $urlFilename, PATHINFO_EXTENSION));
                    $tempPath = sys_get_temp_dir() . '/' . uniqid('mcp_asset_') . ($ext !== '' ? '.' . $ext : '');
                    try {
                        $download = $this->urlImportGuard->download($url, $tempPath);
                        $resource = $this->resourceManager->importResource($tempPath);
                    } finally {
                        // Flow turns warnings into exceptions even with "@", which would replace the original
                        // error (e.g. a rejected URL, where no temporary file has been written)
                        if (is_file($tempPath)) {
                            unlink($tempPath);
                        }
                    }
                    if ($filename === null) {
                        // Keep the file name from the (final, after redirects) URL — the resource would otherwise be
                        // named after the temporary file
                        $finalUrlFilename = rawurldecode(basename((string)parse_url($download['finalUrl'], PHP_URL_PATH)));
                        $filename = $finalUrlFilename !== '' ? $finalUrlFilename : ($urlFilename !== '' ? $urlFilename : 'download');
                        if (pathinfo($filename, PATHINFO_EXTENSION) === '' && $download['contentType'] !== null) {
                            $extension = MediaTypes::getFilenameExtensionsFromMediaType($download['contentType'])[0] ?? null;
                            if ($extension !== null) {
                                $filename .= '.' . $extension;
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                $error = 'Failed to import resource: ' . $e->getMessage();
                return;
            }

            if ($filename !== null) {
                $resource->setFilename($filename);
            }

            $assetModelClass = $this->assetModelMappingStrategy->map($resource);
            $asset = new $assetModelClass($resource);

            if ($title !== null) {
                $asset->setTitle($title);
            }

            if ($caption !== null) {
                $asset->setCaption($caption);
            }

            if ($copyrightNotice !== null) {
                $asset->setCopyrightNotice($copyrightNotice);
            }

            if ($tagLabel !== null) {
                $tag = $this->tagRepository->findOneByLabel($tagLabel);
                if ($tag === null) {
                    $tag = new Tag($tagLabel);
                    $this->tagRepository->add($tag);
                }
                $asset->addTag($tag);
            }

            $this->assetRepository->add($asset);
            $this->persistenceManager->persistAll();
        });

        if ($error !== null) {
            return [['type' => 'text', 'text' => 'Error: ' . $error]];
        }

        $identifier = $this->persistenceManager->getIdentifierByObject($asset);

        return [['type' => 'text', 'text' => json_encode([
            'identifier' => $identifier,
            'title' => $asset->getTitle(),
            'caption' => $asset->getCaption(),
            'copyrightNotice' => $asset->getCopyrightNotice(),
            'filename' => $asset->getResource()->getFilename(),
            'mediaType' => $asset->getResource()->getMediaType(),
            'tag' => $tagLabel,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]];
    }
}
