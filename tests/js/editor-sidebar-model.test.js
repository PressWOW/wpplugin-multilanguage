import {
  buildSidebarModel,
  getLanguageOptions,
  getSelectedLanguage,
} from '../../src/js/editor/sidebarModel';

const bootstrap = {
  postId: 41,
  editUrlTemplate: '/wp-admin/post.php?post={id}&action=edit',
};
const languages = [
  { code: 'de', name: 'German', native_name: 'Deutsch' },
  { code: 'en', name: 'English', native_name: 'English' },
];
const translation = { language: 'de', id: 41 };

describe('sidebarModel', () => {
  test('inserts an inactive current language into display languages', () => {
    const model = buildSidebarModel({
      state: {
        language: 'fr',
        grouped: true,
        languages,
        translations: [],
      },
      bootstrap,
      selectedLanguage: '',
    });
    expect(model.displayLanguages[0]).toEqual({
      code: 'fr',
      name: 'FR',
      native_name: 'FR',
      active: false,
    });
  });

  test('represents an ungrouped post as its own translation', () => {
    const model = buildSidebarModel({
      state: {
        language: 'de',
        grouped: false,
        languages,
        translations: [],
      },
      bootstrap,
      selectedLanguage: 'de',
    });
    expect(model.translationMap.get('de')).toEqual(
      expect.objectContaining({
        language: 'de',
        id: 41,
        editable: true,
      }),
    );
  });

  test('constructs a translation map keyed by language', () => {
    const model = buildSidebarModel({
      state: {
        language: 'de',
        grouped: true,
        languages,
        translations: [translation],
      },
      bootstrap,
      selectedLanguage: 'de',
    });
    expect(model.translationMap.get('de')).toBe(translation);
  });

  test.each(['occupied_hidden', 'trashed', 'stale_missing_object'])(
    'reserves a %s member without inventing a disclosed resource',
    (memberState) => {
      const model = buildSidebarModel({
        state: {
          language: 'de',
          grouped: true,
          languages,
          translations: [translation],
          members: [
            { language: 'de', state: 'active_editable', ...translation },
            { language: 'en', state: memberState },
          ],
        },
        bootstrap,
        selectedLanguage: 'de',
      });

      expect(model.translationMap.get('de')).toEqual({
        ...translation,
        state: 'active_editable',
      });
      expect(model.translationMap.get('en')).toEqual({
        language: 'en',
        state: memberState,
      });
    },
  );

  test('treats missing member state as empty during initialization', () => {
    const model = buildSidebarModel({
      state: {
        language: 'de',
        grouped: true,
        languages,
        translations: [translation],
      },
      bootstrap,
      selectedLanguage: 'de',
    });

    expect(model.translationMap.has('en')).toBe(false);
  });

  test('offers only active writable languages for mutations', () => {
    const model = buildSidebarModel({
      state: {
        language: 'de',
        grouped: true,
        languages: [
          { ...languages[0], active: true, writable: true },
          { ...languages[1], active: true, writable: false },
        ],
        translations: [translation],
      },
      bootstrap,
      selectedLanguage: 'de',
    });
    expect(model.writableLanguages.map((language) => language.code)).toEqual([
      'de',
    ]);
  });

  test('falls back from an unavailable selection to current, then first language', () => {
    expect(getSelectedLanguage('fr', 'de', languages)).toBe('de');
    expect(getSelectedLanguage('fr', 'fr', languages)).toBe('de');
  });

  test('builds selector options with the preferred language label', () => {
    expect(getLanguageOptions(languages)).toEqual([
      { label: 'Deutsch', value: 'de' },
      { label: 'English', value: 'en' },
    ]);
  });
});
