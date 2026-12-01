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

/** Test double for the optional producer's crypto services. */
interface OrchestraCryptoStub
{
  public function canEncrypt(): bool;
  public function canDecrypt(): bool;
  public function getCryptor(string $owner): self;
  public function getAppAsymmetricCryptor(): ?self;
  public function setSealCryptors(array $cryptors): void;
  public function encrypt(?string $data): ?string;
  public function decrypt(?string $data): ?string;
}
