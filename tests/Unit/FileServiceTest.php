<?php

declare(strict_types=1);

namespace OCA\Assinafy\Tests\Unit;

use OCA\Assinafy\Exception\AssinafyException;
use OCA\Assinafy\Service\FileService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class FileServiceTest extends TestCase
{
    #[Test]
    public function missingFolderUsesThePublicNotFoundError(): void
    {
        try {
            $this->service(new NotFoundException())->list('missing');
            self::fail('Missing folder was accepted.');
        } catch (AssinafyException $error) {
            self::assertSame('folder_not_found', $error->errorCode());
            self::assertSame(404, $error->httpStatus());
        }
    }

    #[Test]
    public function missingFileUsesThePublicNotFoundError(): void
    {
        try {
            $this->service(new NotFoundException())->pdf(123);
            self::fail('Missing PDF was accepted.');
        } catch (AssinafyException $error) {
            self::assertSame('file_not_found', $error->errorCode());
            self::assertSame(404, $error->httpStatus());
        }
    }

    #[Test]
    public function parentTraversalIsAMissingFolderNotAServerError(): void
    {
        try {
            $this->service(new NotPermittedException('Invalid path'))->list('Documents/../..');
            self::fail('Parent traversal was accepted.');
        } catch (AssinafyException $error) {
            self::assertSame('folder_not_found', $error->errorCode());
            self::assertSame(404, $error->httpStatus());
        }
    }

    #[Test]
    public function storageFailuresRemainOperationalErrors(): void
    {
        $failure = new RuntimeException('Synthetic storage failure.');
        $this->expectExceptionObject($failure);
        $this->service($failure)->list('contracts');
    }

    #[Test]
    public function pdfRespectsShareDownloadPermission(): void
    {
        $restricted = $this->sharedPdf(false);
        $allowed = $this->sharedPdf(true);

        self::assertSame($allowed, $this->serviceWith([$restricted, $allowed])->pdf(123));
        self::assertSame($allowed, $this->serviceWith([$allowed, $allowed])->pdf(123));
        try {
            $this->serviceWith([$restricted])->pdf(123);
            self::fail('A download-restricted share was exported.');
        } catch (AssinafyException $error) {
            self::assertSame('download_forbidden', $error->errorCode());
            self::assertSame(403, $error->httpStatus());
        }
    }

    private function sharedPdf(bool $download): File
    {
        $attributes = $this->createStub(IAttributes::class);
        $attributes->method('getAttribute')->willReturn($download);
        $share = $this->createStub(IShare::class);
        $share->method('getAttributes')->willReturn($attributes);
        $storage = $this->createStub(ISharedStorage::class);
        $storage->method('instanceOfStorage')->willReturn(true);
        $storage->method('getShare')->willReturn($share);
        $file = $this->createStub(File::class);
        $file->method('getMimetype')->willReturn('application/pdf');
        $file->method('getSize')->willReturn(100);
        $file->method('getStorage')->willReturn($storage);
        return $file;
    }

    private function service(Throwable $failure): FileService
    {
        $folder = $this->createStub(Folder::class);
        $folder->method('get')->willThrowException($failure);
        $folder->method('getById')->willThrowException($failure);
        return $this->serviceFor($folder);
    }

    /** @param list<File> $files */
    private function serviceWith(array $files): FileService
    {
        $folder = $this->createStub(Folder::class);
        $folder->method('getById')->willReturn($files);
        return $this->serviceFor($folder);
    }

    private function serviceFor(Folder $folder): FileService
    {
        $root = $this->createStub(IRootFolder::class);
        $root->method('getUserFolder')->willReturn($folder);
        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn('nextcloud-user');
        $session = $this->createStub(IUserSession::class);
        $session->method('getUser')->willReturn($user);

        return new FileService($root, $session);
    }
}
