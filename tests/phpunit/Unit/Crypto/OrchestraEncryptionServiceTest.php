<?php
/**
 * SPDX-FileCopyrightText: 2026 Claus-Justus Heine
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @author Claus-Justus Heine <himself@claus-justus-heine.de>
 * @license AGPL-3.0-or-later
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

namespace OCA\CAFeVDBMembers\Tests\Unit\Crypto;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

use OCA\CAFeVDBMembers\Crypto\OrchestraEncryptionService;
use OCA\CAFeVDBMembers\Exceptions\EncryptionFailedException;

/** Verify selection of the producer's initialized group cryptor. */
#[CoversClass(OrchestraEncryptionService::class)]
class OrchestraEncryptionServiceTest extends TestCase
{
  public static function operations(): array
  {
    return ['decrypt' => ['decrypt', 'canDecrypt'], 'encrypt' => ['encrypt', 'canEncrypt']];
  }

  #[DataProvider('operations')]
  public function testUsesInitializedManagementCryptor(string $operation, string $capability): void
  {
    $groupCryptor = $this->createMock(OrchestraCryptoStub::class);
    $groupCryptor->expects(self::once())->method($capability)->willReturn(true);
    $userCryptor = $this->createMock(OrchestraCryptoStub::class);
    $userCryptor->expects(self::once())->method($capability)->willReturn(true);

    $keyService = $this->createMock(OrchestraCryptoStub::class);
    $keyService->expects(self::once())->method('getCryptor')->with('member')->willReturn($userCryptor);
    $orchestraService = $this->createMock(OrchestraCryptoStub::class);
    $orchestraService->expects(self::once())->method('getAppAsymmetricCryptor')->willReturn($groupCryptor);
    $sealCryptor = $this->createMock(OrchestraCryptoStub::class);
    $sealCryptor->expects(self::once())->method('setSealCryptors')->with([
      '@board' => $groupCryptor,
      'member' => $userCryptor,
    ]);
    $sealCryptor->expects(self::once())->method($operation)->with('data')->willReturn('result');
    $container = $this->container($keyService, $orchestraService, $sealCryptor);

    $service = new OrchestraEncryptionService($container, 'board');
    self::assertSame('result', $service->$operation('data', ['@board', 'member']));
  }

  public function testOtherRecipientsStayLazy(): void
  {
    $cryptor = $this->createStub(OrchestraCryptoStub::class);
    $cryptor->method('canDecrypt')->willReturn(true);
    $keyService = $this->createMock(OrchestraCryptoStub::class);
    $keyService->expects(self::once())->method('getCryptor')->with('@other')->willReturn($cryptor);
    $sealCryptor = $this->createMock(OrchestraCryptoStub::class);
    $sealCryptor->expects(self::once())->method('setSealCryptors')->with(['@other' => $cryptor]);
    $sealCryptor->method('decrypt')->willReturn('result');
    $container = $this->container($keyService, null, $sealCryptor);

    self::assertSame('result', (new OrchestraEncryptionService($container, 'board'))->decrypt('data', ['@other']));
  }

  public function testUnavailableKeyFailsDecryption(): void
  {
    $cryptor = $this->createStub(OrchestraCryptoStub::class);
    $cryptor->method('canDecrypt')->willReturn(false);
    $keyService = $this->createMock(OrchestraCryptoStub::class);
    $keyService->expects(self::once())->method('getCryptor')->with('@board')->willReturn($cryptor);
    $orchestraService = $this->createStub(OrchestraCryptoStub::class);
    $orchestraService->method('getAppAsymmetricCryptor')->willReturn(null);
    $sealCryptor = $this->createMock(OrchestraCryptoStub::class);
    $sealCryptor->expects(self::once())->method('setSealCryptors')->with([]);
    $sealCryptor->method('decrypt')->willThrowException(new EncryptionFailedException('No usable key'));
    $container = $this->container($keyService, $orchestraService, $sealCryptor);

    $this->expectException(EncryptionFailedException::class);
    (new OrchestraEncryptionService($container, 'board'))->decrypt('data', ['@board']);
  }

  private function container(
    OrchestraCryptoStub $keyService,
    ?OrchestraCryptoStub $orchestraService,
    OrchestraCryptoStub $sealCryptor,
  ): ContainerInterface {
    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')->willReturnCallback(static function(string $id) use (
      $keyService,
      $orchestraService,
      $sealCryptor,
    ): object {
      return match ($id) {
        'OCA\\CAFEVDB\\Crypto\\AsymmetricKeyService' => $keyService,
        'OCA\\CAFEVDB\\Crypto\\SealCryptor' => $sealCryptor,
        'OCA\\CAFEVDB\\Service\\EncryptionService' => $orchestraService
          ?? throw new LogicException('Management service must not be resolved.'),
        default => throw new LogicException('Unexpected service: ' . $id),
      };
    });
    return $container;
  }
}
