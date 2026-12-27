/**
 * Editor REST client contract tests.
 */

jest.mock(
  '@wordpress/api-fetch',
  () => ({
    __esModule: true,
    default: jest.fn(),
  }),
  { virtual: true },
);

import apiFetch from '@wordpress/api-fetch';
import {
  changeLanguage,
  createTranslation,
  getEditorState,
  linkTranslation,
  searchLinkCandidates,
  unlinkTranslation,
} from '../../src/js/editor/api';

const config = {
  postId: 41,
  nonce: 'rest-nonce',
};

describe('editor REST client', () => {
  beforeEach(() => apiFetch.mockReset());

  test('loads active languages and the authoritative translation map', async () => {
    apiFetch
      .mockResolvedValueOnce([{ code: 'de' }, { code: 'en' }])
      .mockResolvedValueOnce({
        id: 41,
        kind: 'post',
        language: 'de',
        translations: [{ language: 'de', id: 41, url: '/de/example/' }],
      });

    await expect(getEditorState(config)).resolves.toMatchObject({
      language: 'de',
      languages: [{ code: 'de' }, { code: 'en' }],
    });
    expect(apiFetch).toHaveBeenNthCalledWith(
      1,
      expect.objectContaining({ path: '/pwmlang/v1/languages?active=true' }),
    );
    expect(apiFetch).toHaveBeenNthCalledWith(
      2,
      expect.objectContaining({
        path: '/pwmlang/v1/translations/post/41?context=edit',
        headers: { 'X-WP-Nonce': 'rest-nonce' },
      }),
    );
  });

  test.each([
    [
      'createTranslation',
      () => createTranslation(config, 'en'),
      {
        path: '/pwmlang/v1/translations/posts/41/create',
        method: 'POST',
        data: { language: 'en' },
      },
    ],
    [
      'changeLanguage',
      () => changeLanguage(config, 'en'),
      {
        path: '/pwmlang/v1/objects/post/41/language',
        method: 'POST',
        data: { language: 'en' },
      },
    ],
    [
      'unlinkTranslation',
      () => unlinkTranslation(config),
      { path: '/pwmlang/v1/translations/post/41/link', method: 'DELETE' },
    ],
    [
      'linkTranslation',
      () => linkTranslation(config, 99, 'en', 'a'.repeat(64)),
      {
        path: '/pwmlang/v1/translations/post/41/link',
        method: 'POST',
        data: {
          target_id: 99,
          language: 'en',
          confirmation_token: 'a'.repeat(64),
        },
      },
    ],
  ])(
    '%s sends the REST nonce and exact mutation payload',
    async (label, call, expected) => {
      apiFetch.mockResolvedValue({});
      await call();
      expect(apiFetch).toHaveBeenCalledWith({
        ...expected,
        headers: { 'X-WP-Nonce': 'rest-nonce' },
      });
    },
  );

  test('normalizes REST failures without exposing server internals', async () => {
    apiFetch.mockRejectedValue({
      code: 'pwmlang_group_conflict',
      message: '<b>database details</b>',
      data: { status: 409, trace: '/private/path' },
    });

    await expect(changeLanguage(config, 'en')).rejects.toEqual({
      code: 'pwmlang_group_conflict',
      status: 409,
      effects: [],
      confirmationToken: '',
      message: 'The translation group changed. Reload and try again.',
    });
  });

  test('searches encoded candidates with a bounded query and abort signal', async () => {
    apiFetch.mockResolvedValue([]);
    const signal = new AbortController().signal;
    await searchLinkCandidates(config, `A post / ${'x'.repeat(120)}`, signal);
    expect(apiFetch).toHaveBeenCalledWith({
      path: `/pwmlang/v1/translations/post/41/candidates?search=${encodeURIComponent(
        `A post / ${'x'.repeat(120)}`.slice(0, 100),
      )}`,
      signal,
      headers: { 'X-WP-Nonce': 'rest-nonce' },
    });
  });

  test('preserves only safe confirmation metadata from confirmation errors', async () => {
    apiFetch.mockRejectedValue({
      code: 'pwmlang_confirmation_required',
      data: {
        status: 409,
        effects: ['leave_other_group'],
        confirmation_token: 'b'.repeat(64),
        trace: '/private/path',
      },
    });
    await expect(linkTranslation(config, 99, 'en')).rejects.toMatchObject({
      code: 'pwmlang_confirmation_required',
      effects: ['leave_other_group'],
      confirmationToken: 'b'.repeat(64),
    });
  });
});
