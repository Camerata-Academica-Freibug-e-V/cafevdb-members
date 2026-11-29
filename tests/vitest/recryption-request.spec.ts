import axios from '@nextcloud/axios';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { getRecryptionRequest, submitRecryptionRequest } from '../../src/services/recryption-request.ts';

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn() } }));
vi.mock('@nextcloud/l10n', () => ({ translate: (_app: string, text: string) => text }));
vi.mock('@nextcloud/router', () => ({
  generateOcsUrl: (url: string, parameters: { userId: string }) => url.replace('{userId}', encodeURIComponent(parameters.userId)),
}));
vi.mock('../../src/config.ts', () => ({ appName: 'cafevdbmembers' }));

const envelope = (data: unknown, meta: unknown = { status: 'ok', statuscode: 200 }) => ({ ocs: { meta, data } });
const lookup = (requests: unknown = [], messages: unknown = []) => envelope({ requests, messages });
const submission = (ownerId: unknown = 'member', timestamp: unknown = 123) => envelope({ ownerId, request: { timestamp } });

describe('CafeVDB recryption request client', () => {
  beforeEach(() => vi.resetAllMocks());

  it('retrieves empty and pending requests with the required OCS header', async () => {
    vi.mocked(axios.get)
      .mockResolvedValueOnce({ data: lookup() })
      .mockResolvedValueOnce({ data: lookup([{ userId: 'member', timeStamp: 123 }], ['Pending']) });
    await expect(getRecryptionRequest('member')).resolves.toBeNull();
    await expect(getRecryptionRequest('member')).resolves.toBe(123);
    expect(axios.get).toHaveBeenCalledWith(
      'apps/cafevdb/api/v1/maintenance/encryption/recrypt/member?format=json',
      { headers: { 'OCS-APIRequest': 'true' } },
    );
  });

  it.each([
    undefined,
    {},
    envelope({ requests: [], messages: [] }, { status: 'ok' }),
    envelope({ requests: [], messages: [] }, { status: 'failure', statuscode: 200, message: 'Rejected' }),
    envelope({ requests: [], messages: [] }, { status: 'ok', statuscode: 400 }),
    lookup([], [123]),
    lookup([{ userId: 'other', timeStamp: 123 }]),
    lookup([{ userId: 'member', timeStamp: 1 }, { userId: 'member', timeStamp: 2 }]),
    lookup([{ userId: 'member', timeStamp: 1.5 }]),
    lookup([{ userId: 'member', timeStamp: Number.MAX_SAFE_INTEGER + 1 }]),
    lookup([{ userId: 'member', timestamp: 123 }]),
  ])('rejects invalid lookup responses %#', async data => {
    vi.mocked(axios.get).mockResolvedValueOnce({ data });
    await expect(getRecryptionRequest('member')).rejects.toThrow();
  });

  it('submits using the acknowledgement shape and escaped user ID', async () => {
    vi.mocked(axios.put).mockResolvedValueOnce({ data: submission('member/name') });
    await expect(submitRecryptionRequest('member/name')).resolves.toBeUndefined();
    expect(axios.put).toHaveBeenCalledWith(
      'apps/cafevdb/api/v1/maintenance/encryption/recrypt/member%2Fname?format=json',
      undefined,
      { headers: { 'OCS-APIRequest': 'true' } },
    );
  });

  it.each([
    undefined,
    envelope({ ownerId: 'member', request: { timeStamp: 123 } }),
    submission('other'),
    submission('member', NaN),
    submission('member', 0.1),
    submission('member', Number.MAX_SAFE_INTEGER + 1),
    envelope({ ownerId: 'member', request: { timestamp: 123 } }, { status: 'failure', statuscode: 403, message: 'Denied' }),
  ])('rejects invalid submission acknowledgements %#', async data => {
    vi.mocked(axios.put).mockResolvedValueOnce({ data });
    await expect(submitRecryptionRequest('member')).rejects.toThrow();
  });

  it.each([401, 403])('preserves HTTP %i request errors', async status => {
    const error = { isAxiosError: true, response: { status, data: { ocs: { meta: { message: 'Denied' } } } } };
    vi.mocked(axios.get).mockRejectedValueOnce(error);
    vi.mocked(axios.put).mockRejectedValueOnce(error);
    await expect(getRecryptionRequest('member')).rejects.toBe(error);
    await expect(submitRecryptionRequest('member')).rejects.toBe(error);
  });
});
