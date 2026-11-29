/**
 * @copyright Copyright (c) 2026 Claus-Justus Heine
 * @license AGPL-3.0-or-later
 */

import type { operations } from '../../openapi/cafevdb.d.ts';

import axios from '@nextcloud/axios';
import { translate as t } from '@nextcloud/l10n';
import { generateOcsUrl } from '@nextcloud/router';
import { appName } from '../config.ts';

type LookupResponse = operations['encryption-get-recrypt-request']['responses'][200]['content']['application/json'];
type SubmissionResponse = operations['encryption-put-recrypt-request']['responses'][200]['content']['application/json'];

const isRecord = (value: unknown): value is Record<string, unknown> =>
  value !== null && typeof value === 'object' && !Array.isArray(value);

const invalidResponse = (): TypeError => new TypeError(t(appName, 'Invalid recryption request response.'));

const responseData = (value: unknown): unknown => {
  if (!isRecord(value) || !isRecord(value.ocs) || !isRecord(value.ocs.meta) || !('data' in value.ocs)) {
    throw invalidResponse();
  }
  const { meta, data } = value.ocs;
  if (typeof meta.status !== 'string' || typeof meta.statuscode !== 'number'
    || ('message' in meta && typeof meta.message !== 'string')) {
    throw invalidResponse();
  }
  if (meta.status !== 'ok' || meta.statuscode !== 200) {
    throw new Error(typeof meta.message === 'string' && meta.message.trim()
      ? meta.message
      : t(appName, 'The recryption request was not successful.'));
  }
  return data;
};

const assertLookupResponse: (value: unknown, userId: string) => asserts value is LookupResponse = (value, userId) => {
  const data = responseData(value);
  if (!isRecord(data) || !Array.isArray(data.requests) || data.requests.length > 1
    || !Array.isArray(data.messages) || !data.messages.every((message) => typeof message === 'string')) {
    throw invalidResponse();
  }
  if (data.requests.length === 1) {
    const request = data.requests[0];
    if (!isRecord(request) || request.userId !== userId
      || typeof request.timeStamp !== 'number' || !Number.isSafeInteger(request.timeStamp)) {
      throw invalidResponse();
    }
  }
};

const assertSubmissionResponse: (value: unknown, userId: string) => asserts value is SubmissionResponse = (value, userId) => {
  const data = responseData(value);
  if (!isRecord(data) || data.ownerId !== userId || !isRecord(data.request)
    || typeof data.request.timestamp !== 'number' || !Number.isSafeInteger(data.request.timestamp)) {
    throw invalidResponse();
  }
};

const requestUrl = (userId: string): string =>
  generateOcsUrl('apps/cafevdb/api/v1/maintenance/encryption/recrypt/{userId}', { userId }) + '?format=json';

const requestOptions = { headers: { 'OCS-APIRequest': 'true' } };

/**
 * Look up the current user's pending recryption request.
 *
 * @param userId The current user's ID.
 * @return The request timestamp, or null if no request is pending.
 */
export const getRecryptionRequest = async (userId: string): Promise<number|null> => {
  const response = await axios.get<unknown>(requestUrl(userId), requestOptions);
  assertLookupResponse(response.data, userId);
  return response.data.ocs.data.requests[0]?.timeStamp ?? null;
};

/**
 * Submit a recryption request and validate the server's acknowledgement.
 *
 * @param userId The current user's ID.
 */
export const submitRecryptionRequest = async (userId: string): Promise<void> => {
  const response = await axios.put<unknown>(requestUrl(userId), undefined, requestOptions);
  assertSubmissionResponse(response.data, userId);
};
