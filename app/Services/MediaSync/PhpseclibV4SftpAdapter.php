<?php

namespace App\Services\MediaSync;

use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Net\SFTP;
use phpseclib4\Net\SFTP\FileType;
use RuntimeException;
use Throwable;

/**
 * Flysystem v3 SFTP adapter backed by phpseclib v4 (already required by Laravel Passport).
 */
class PhpseclibV4SftpAdapter implements FilesystemAdapter
{
    private ?SFTP $connection = null;
    private string $root;

    public function __construct(private array $config)
    {
        $this->root = trim((string) ($config['root'] ?? '/'));
        if ($this->root === '') {
            $this->root = '/';
        }
    }

    public function fileExists(string $path): bool
    {
        try {
            return $this->connect()->is_file($this->prefixPath($path));
        } catch (Throwable $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    public function directoryExists(string $path): bool
    {
        try {
            return $this->connect()->is_dir($this->prefixPath($path));
        } catch (Throwable $e) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $e);
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        try {
            $sftp = $this->connect();
            $this->ensureParentDirectory($path);
            $sftp->put($this->prefixPath($path), $contents, SFTP::SOURCE_STRING);
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        if (!is_resource($contents)) {
            throw UnableToWriteFile::atLocation($path, 'Provided contents is not a valid stream resource.');
        }

        try {
            $sftp = $this->connect();
            $this->ensureParentDirectory($path);
            $sftp->put($this->prefixPath($path), $contents);
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function read(string $path): string
    {
        try {
            $content = $this->connect()->get($this->prefixPath($path));
            if ($content === null) {
                throw new RuntimeException('Remote SFTP file returned null.');
            }

            return $content;
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    public function readStream(string $path)
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw UnableToReadFile::fromLocation($path, 'Unable to open temporary stream.');
        }

        try {
            $this->connect()->get($this->prefixPath($path), $stream);
            rewind($stream);

            return $stream;
        } catch (Throwable $e) {
            fclose($stream);
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    public function delete(string $path): void
    {
        try {
            $sftp = $this->connect();
            $remotePath = $this->prefixPath($path);
            if ($sftp->file_exists($remotePath)) {
                $sftp->delete($remotePath, false);
            }
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function deleteDirectory(string $path): void
    {
        try {
            $sftp = $this->connect();
            $remotePath = $this->prefixPath($path);
            if ($sftp->is_dir($remotePath)) {
                $sftp->delete($remotePath, true);
            }
        } catch (Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        try {
            $sftp = $this->connect();
            $remotePath = $this->prefixPath($path);
            if (!$sftp->is_dir($remotePath)) {
                $sftp->mkdir($remotePath, -1, true);
            }
        } catch (Throwable $e) {
            throw UnableToCreateDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'SFTP visibility changes are not supported.');
    }

    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, 'SFTP visibility metadata is not supported.');
    }

    public function mimeType(string $path): FileAttributes
    {
        try {
            $contents = $this->read($path);
            $mime = (new FinfoMimeTypeDetector())->detectMimeType($path, $contents);
            if ($mime === null) {
                throw new RuntimeException('Unable to detect MIME type.');
            }

            return new FileAttributes($path, mimeType: $mime);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::mimeType($path, $e->getMessage(), $e);
        }
    }

    public function lastModified(string $path): FileAttributes
    {
        try {
            $stat = $this->connect()->stat($this->prefixPath($path));
            if (!isset($stat['mtime'])) {
                throw new RuntimeException('Missing mtime in SFTP stat response.');
            }

            return new FileAttributes($path, lastModified: (int) $stat['mtime']);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::lastModified($path, $e->getMessage(), $e);
        }
    }

    public function fileSize(string $path): FileAttributes
    {
        try {
            $stat = $this->connect()->stat($this->prefixPath($path));
            if (!isset($stat['size'])) {
                throw new RuntimeException('Missing size in SFTP stat response.');
            }

            return new FileAttributes($path, fileSize: (int) $stat['size']);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::fileSize($path, $e->getMessage(), $e);
        }
    }

    public function listContents(string $path, bool $deep): iterable
    {
        try {
            $sftp = $this->connect();
            $entries = $sftp->rawlist($this->prefixPath($path));
        } catch (Throwable $e) {
            throw UnableToListContents::atLocation($path, $deep, $e);
        }

        $base = trim(str_replace('\\', '/', $path), '/');
        if ($base === '.') {
            $base = '';
        }

        foreach ($entries as $name => $entry) {
            if ($name === '.' || $name === '..' || !is_array($entry)) {
                continue;
            }

            $childPath = $base === '' ? (string) $name : $base . '/' . $name;
            $lastModified = isset($entry['mtime']) ? (int) $entry['mtime'] : null;

            if (($entry['type'] ?? null) === FileType::DIRECTORY) {
                yield new DirectoryAttributes($childPath, null, $lastModified);
                if ($deep) {
                    yield from $this->listContents($childPath, true);
                }
            } else {
                $size = isset($entry['size']) ? (int) $entry['size'] : null;
                yield new FileAttributes($childPath, $size, null, $lastModified);
            }
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        if ($source === $destination) {
            throw UnableToMoveFile::sourceAndDestinationAreTheSame($source, $destination);
        }

        try {
            $sftp = $this->connect();
            $this->ensureParentDirectory($destination);
            $sftp->rename($this->prefixPath($source), $this->prefixPath($destination));
        } catch (Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        if ($source === $destination) {
            throw UnableToCopyFile::sourceAndDestinationAreTheSame($source, $destination);
        }

        $stream = null;
        try {
            $stream = $this->readStream($source);
            $this->writeStream($destination, $stream, $config);
        } catch (Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function connect(): SFTP
    {
        if ($this->connection !== null && $this->connection->isConnected() && $this->connection->isAuthenticated()) {
            return $this->connection;
        }

        $host = trim((string) ($this->config['host'] ?? ''));
        $username = trim((string) ($this->config['username'] ?? ''));
        $password = (string) ($this->config['password'] ?? '');
        $privateKey = $this->config['privateKey'] ?? null;
        $passphrase = $this->config['passphrase'] ?? null;
        $port = (int) ($this->config['port'] ?? 22);
        $timeout = (int) ($this->config['timeout'] ?? 30);

        if ($host === '' || $username === '') {
            throw new RuntimeException('SFTP host and username must be configured.');
        }

        $credential = $privateKey
            ? PublicKeyLoader::load((string) $privateKey, $passphrase ? (string) $passphrase : false)
            : $password;

        $sftp = new SFTP($host, $port > 0 ? $port : 22, $timeout > 0 ? $timeout : 30);
        if (!$sftp->login($username, $credential)) {
            throw new RuntimeException("SFTP login failed for {$username}@{$host}:{$port}.");
        }

        $this->connection = $sftp;

        return $this->connection;
    }

    private function prefixPath(string $path): string
    {
        $normalized = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($normalized === '' || $normalized === '.') {
            return $this->root === '' ? '.' : $this->root;
        }

        if ($this->root === '' || $this->root === '.') {
            return $normalized;
        }

        if ($this->root === '/') {
            return '/' . $normalized;
        }

        return rtrim($this->root, '/') . '/' . $normalized;
    }

    private function ensureParentDirectory(string $path): void
    {
        $dir = dirname(str_replace('\\', '/', ltrim($path, '/')));
        if ($dir !== '' && $dir !== '.') {
            $this->createDirectory($dir, new Config());
        }
    }
}
