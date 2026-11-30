<?php
/**
 * SPDX-FileCopyrightText: 2026 Claus-Justus Heine
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\CAFeVDBMembers\Tests\Unit\Controller;

use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

use OCA\CAFeVDBMembers\Controller\DatabaseStorageScanController;
use OCA\CAFeVDBMembers\Storage\Database\ScanService;

/** Check the scan endpoint's HTTP responses. */
#[CoversClass(DatabaseStorageScanController::class)]
class DatabaseStorageScanControllerTest extends TestCase
{
  /** @return void */
  public function testScanResultsHaveMeaningfulHttpStatuses(): void
  {
    $scanner = $this->createStub(ScanService::class);
    $scanner->method('scan')->willReturn(
      ScanService::SCANNED,
      ScanService::THROTTLED,
      ScanService::BUSY,
      ScanService::NO_MOUNT,
      ScanService::UNAVAILABLE,
    );
    $controller = new DatabaseStorageScanController(
      'cafevdbmembers',
      $this->createStub(IRequest::class),
      $scanner,
      $this->createStub(LoggerInterface::class),
    );

    foreach ([
      'scanned' => Http::STATUS_OK,
      'throttled' => Http::STATUS_TOO_MANY_REQUESTS,
      'busy' => Http::STATUS_LOCKED,
      'no-mount' => Http::STATUS_NOT_FOUND,
      'unavailable' => Http::STATUS_SERVICE_UNAVAILABLE,
    ] as $status => $httpStatus) {
      $response = $controller->scan();
      self::assertSame($httpStatus, $response->getStatus());
      self::assertSame(['status' => $status], $response->getData());
    }
  }

  /** @return void */
  public function testUnexpectedFailureIsLoggedAndReturnsAnError(): void
  {
    $exception = new RuntimeException('Scan failed');
    $scanner = $this->createStub(ScanService::class);
    $scanner->method('scan')->willThrowException($exception);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::once())
      ->method('error')
      ->with('Authenticated database-storage scan failed.', ['exception' => $exception]);
    $controller = new DatabaseStorageScanController(
      'cafevdbmembers',
      $this->createStub(IRequest::class),
      $scanner,
      $logger,
    );

    $response = $controller->scan();
    self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
    self::assertSame(['status' => 'error'], $response->getData());
  }

  /** @return void */
  public function testUnknownResultIsAnError(): void
  {
    $scanner = $this->createStub(ScanService::class);
    $scanner->method('scan')->willReturn('unexpected');
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects(self::once())->method('error');
    $controller = new DatabaseStorageScanController(
      'cafevdbmembers',
      $this->createStub(IRequest::class),
      $scanner,
      $logger,
    );

    $response = $controller->scan();
    self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
    self::assertSame(['status' => 'error'], $response->getData());
  }
}
