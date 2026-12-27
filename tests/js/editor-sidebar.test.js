/**
 * Gutenberg translation-sidebar component tests.
 */

import { createRoot } from 'react-dom/client';
import { act } from 'react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { TranslationSidebar } from '../../src/js/editor/TranslationSidebar';
import { registerEditorPlugin } from '../../src/js/editor';
import { GroupActions } from '../../src/js/editor/GroupActions';
import { registerPlugin } from '@wordpress/plugins';

expect.extend(toHaveNoViolations);
global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock(
  '@wordpress/components',
  () => {
    const React = require('@wordpress/element');
    const Button = ({
      children,
      isBusy,
      isDestructive,
      variant,
      size,
      ...props
    }) => (
      <button aria-busy={isBusy || undefined} {...props}>
        {children}
      </button>
    );
    const SelectControl = ({ label, value, options, onChange, disabled }) => (
      <label>
        {label}
        <select
          value={value}
          onChange={(event) => onChange(event.target.value)}
          disabled={disabled}
        >
          {options.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </select>
      </label>
    );
    const TextControl = ({
      label,
      value,
      onChange,
      disabled,
      type = 'text',
    }) => (
      <label>
        {label}
        <input
          type={type}
          value={value}
          onChange={(event) => onChange(event.target.value)}
          disabled={disabled}
        />
      </label>
    );
    const Notice = ({ children }) => <div>{children}</div>;
    const ComboboxControl = ({
      label,
      options,
      onFilterValueChange,
      onChange,
      disabled,
      isLoading,
      __experimentalRenderItem,
    }) => (
      <label>
        {label}
        <input
          role="combobox"
          aria-expanded="false"
          aria-controls="candidate-options"
          disabled={disabled}
          aria-busy={isLoading || undefined}
          onChange={(event) => onFilterValueChange(event.target.value)}
        />
        <span id="candidate-options">
          {options.map((item) => (
            <button
              key={item.value}
              type="button"
              className="candidate-option"
              onClick={() => onChange(item.value)}
            >
              {__experimentalRenderItem({ item })}
            </button>
          ))}
        </span>
      </label>
    );
    const Spinner = () => <span role="status">Loading</span>;
    const PanelBody = ({ children, title }) => (
      <section aria-label={title}>{children}</section>
    );
    return {
      Button,
      ComboboxControl,
      Notice,
      PanelBody,
      SelectControl,
      Spinner,
      TextControl,
    };
  },
  { virtual: true },
);

jest.mock(
  '@wordpress/editor',
  () => ({
    PluginSidebar: ({ children, title }) => (
      <aside aria-label={title}>{children}</aside>
    ),
  }),
  { virtual: true },
);

jest.mock(
  '@wordpress/plugins',
  () => ({
    registerPlugin: jest.fn(),
  }),
  { virtual: true },
);

jest.mock(
  '@wordpress/data',
  () => ({
    select: () => ({
      isEditedPostDirty: () => false,
      didPostSaveRequestFail: () => false,
    }),
    dispatch: () => ({
      savePost: jest.fn().mockResolvedValue(undefined),
    }),
  }),
  { virtual: true },
);

jest.mock(
  '@wordpress/api-fetch',
  () => ({
    __esModule: true,
    default: jest.fn(),
  }),
  { virtual: true },
);

jest.mock(
  '@wordpress/i18n',
  () => ({
    __: (text) => text,
    sprintf: (pattern, ...values) =>
      values.reduce(
        (output, value) => output.replace(/%(?:\d+\$)?[ds]/, value),
        pattern,
      ),
  }),
  { virtual: true },
);

const bootstrap = {
  postId: 41,
  postType: 'post',
  nonce: 'nonce',
  editUrlTemplate: '/wp-admin/post.php?post={id}&action=edit',
};
const state = {
  id: 41,
  kind: 'post',
  language: 'de',
  grouped: true,
  languages: [
    {
      code: 'de',
      name: 'German',
      native_name: 'Deutsch',
      default: true,
      active: true,
      writable: true,
      flag_url: '/de.svg',
    },
    {
      code: 'en',
      name: 'English',
      native_name: 'English',
      default: false,
      active: true,
      writable: true,
      flag_url: '/en.svg',
    },
  ],
  translations: [
    {
      language: 'de',
      id: 41,
      url: '/de/example/',
      editable: true,
      edit_url: '/wp-admin/post.php?post=41&action=edit',
    },
  ],
};

const flush = () => act(async () => Promise.resolve());
const setValue = (element, value) => {
  const prototype =
    element instanceof HTMLSelectElement
      ? HTMLSelectElement.prototype
      : HTMLInputElement.prototype;
  Object.getOwnPropertyDescriptor(prototype, 'value').set.call(element, value);
  element.dispatchEvent(new Event('input', { bubbles: true }));
  element.dispatchEvent(new Event('change', { bubbles: true }));
};

describe('TranslationSidebar', () => {
  let container;
  let root;
  let api;
  let saveEditor;

  beforeEach(async () => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    api = {
      getEditorState: jest.fn().mockResolvedValue(state),
      createTranslation: jest.fn().mockResolvedValue({ id: 52 }),
      changeLanguage: jest.fn().mockResolvedValue({ language: 'en' }),
      unlinkTranslation: jest.fn().mockResolvedValue({ translations: {} }),
      linkTranslation: jest
        .fn()
        .mockResolvedValue({ translations: { de: 41, en: 52 } }),
      searchLinkCandidates: jest.fn().mockResolvedValue([]),
    };
    saveEditor = jest.fn().mockResolvedValue(undefined);
  });

  afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    if (jest.isMockFunction(window.confirm)) {
      window.confirm.mockRestore();
    }
  });

  async function render(props = {}) {
    await act(async () => {
      root.render(
        <TranslationSidebar
          bootstrap={bootstrap}
          apiClient={api}
          saveEditor={saveEditor}
          {...props}
        />,
      );
    });
    await flush();
  }

  async function selectCandidate(candidate, search = candidate.title) {
    api.searchLinkCandidates.mockResolvedValueOnce([candidate]);
    jest.useFakeTimers();
    await act(async () =>
      setValue(container.querySelector('[role="combobox"]'), search),
    );
    await act(async () => {
      jest.advanceTimersByTime(250);
      await Promise.resolve();
    });
    jest.useRealTimers();
    await act(async () => container.querySelector('.candidate-option').click());
  }

  test('shows flagged language rows without summary counts or codes', async () => {
    await render();
    expect(container.textContent).toContain('Deutsch');
    expect(container.textContent).toContain('English');
    expect(container.textContent).not.toContain('Current language:');
    expect(container.textContent).not.toContain('1 translation');
    expect(container.querySelector('.pwmlang-editor__code')).toBeNull();
    expect(container.querySelectorAll('img[src$=".svg"]')).toHaveLength(4);
    expect(
      container.querySelector('.pwmlang-editor__current').textContent,
    ).toContain('Current');
  });

  test.each(['occupied_hidden', 'trashed', 'stale_missing_object'])(
    'shows a %s language without Edit or Create controls',
    async (memberState) => {
      api.getEditorState.mockResolvedValue({
        ...state,
        members: [
          {
            ...state.translations[0],
            state: 'active_editable',
          },
          { language: 'en', state: memberState },
        ],
      });
      await render();

      expect(container.textContent).toContain('Unavailable');
      expect(
        container.querySelector(
          '[aria-label="English translation is unavailable"]',
        ),
      ).not.toBeNull();
      expect(
        container.querySelector('[aria-label="Edit English translation"]'),
      ).toBeNull();
      expect(
        container.querySelector('[aria-label="Create English translation"]'),
      ).toBeNull();
    },
  );

  test('shows an editable inactive current language while offering an active replacement', async () => {
    api.getEditorState.mockResolvedValue({
      ...state,
      language: 'en',
      languages: [state.languages[0]],
      translations: [
        {
          ...state.translations[0],
          language: 'en',
        },
      ],
    });
    await render();
    expect(container.textContent).toContain('EN');
    expect(container.textContent).toContain('Deutsch');
    expect(container.querySelector('select').value).toBe('de');
    expect(
      [...container.querySelectorAll('button')].find(
        (item) => item.textContent === 'Change language',
      ).disabled,
    ).toBe(false);
  });

  test('creates from the current source and navigates to the saved draft', async () => {
    const navigate = jest.fn();
    await render({ navigate });
    const button = container.querySelector(
      '[aria-label="Create English translation"]',
    );
    await act(async () => button.click());
    expect(saveEditor).toHaveBeenCalledTimes(1);
    expect(api.createTranslation).toHaveBeenCalledWith(bootstrap, 'en');
    expect(api.getEditorState).toHaveBeenCalledTimes(2);
    expect(navigate).toHaveBeenCalledWith(
      '/wp-admin/post.php?post=52&action=edit',
    );
  });

  test('offers only a frontend view for a visible translation the user cannot edit', async () => {
    api.getEditorState.mockResolvedValue({
      ...state,
      translations: [
        state.translations[0],
        {
          language: 'en',
          id: 52,
          url: '/en/example/',
          editable: false,
          edit_url: null,
        },
      ],
    });
    await render();
    const english = container.querySelector('a[href="/en/example/"]');
    expect(english.textContent).toBe('View');
    expect(container.querySelector('a[href*="post=52"]')).toBeNull();
  });

  test('aborts translation mutation when Gutenberg cannot save current edits', async () => {
    saveEditor.mockRejectedValue({
      code: 'pwmlang_editor_save_failed',
      message: 'Save the current post before changing its translations.',
    });
    await render();
    const button = container.querySelector(
      '[aria-label="Create English translation"]',
    );
    await act(async () => button.click());
    expect(api.createTranslation).not.toHaveBeenCalled();
    expect(container.querySelector('[role="alert"]').textContent).toContain(
      'Save the current post',
    );
  });

  test('changes language, reloads authoritative state, and focuses a success announcement', async () => {
    await render();
    await act(async () => setValue(container.querySelector('select'), 'en'));
    const change = [...container.querySelectorAll('button')].find(
      (item) => item.textContent === 'Change language',
    );
    await act(async () => change.click());
    expect(api.changeLanguage).toHaveBeenCalledWith(bootstrap, 'en');
    expect(api.getEditorState).toHaveBeenCalledTimes(2);
    const success = container.querySelector('[role="status"][tabindex="-1"]');
    expect(success.textContent).toContain('Translations updated');
    expect(document.activeElement).toBe(success);
  });

  test('disables all mutations while a request is saving', async () => {
    let resolve;
    api.changeLanguage.mockReturnValue(
      new Promise((done) => {
        resolve = done;
      }),
    );
    await render();
    await act(async () => setValue(container.querySelector('select'), 'en'));
    const change = [...container.querySelectorAll('button')].find(
      (item) => item.textContent === 'Change language',
    );
    await act(async () => change.click());
    expect(
      [...container.querySelectorAll('button')].every(
        (button) => button.disabled,
      ),
    ).toBe(true);
    await act(async () => resolve({ language: 'de' }));
  });

  test('announces permission and conflict failures with safe messages', async () => {
    api.unlinkTranslation.mockRejectedValue({
      code: 'pwmlang_forbidden',
      message: 'You cannot edit every affected object.',
    });
    await render();
    const unlink = [...container.querySelectorAll('button')].find(
      (item) => item.textContent === 'Remove from translations',
    );
    await act(async () => unlink.click());
    expect(container.querySelector('[role="alert"]').textContent).toContain(
      'cannot edit',
    );
    expect(document.activeElement).toBe(
      container.querySelector('[role="alert"]'),
    );
  });

  test('unlinks and reloads the complete group state', async () => {
    await render();
    const unlink = [...container.querySelectorAll('button')].find(
      (item) => item.textContent === 'Remove from translations',
    );
    await act(async () => unlink.click());
    expect(api.unlinkTranslation).toHaveBeenCalledWith(bootstrap);
    expect(api.getEditorState).toHaveBeenCalledTimes(2);
  });

  test('renders and focuses a reload failure without announcing mutation success', async () => {
    api.getEditorState.mockResolvedValueOnce(state).mockRejectedValue({
      code: 'pwmlang_request_failed',
      message: 'The translation state could not be reloaded.',
    });
    await render();
    const unlink = [...container.querySelectorAll('button')].find(
      (item) => item.textContent === 'Remove from translations',
    );
    await act(async () => unlink.click());
    const error = container.querySelector('[role="alert"]');
    expect(error.textContent).toContain('could not be reloaded');
    expect(document.activeElement).toBe(error);
    expect(
      container.querySelector('[role="status"][tabindex="-1"]'),
    ).toBeNull();
    expect(unlink.disabled).toBe(false);
  });

  test('shows the approved labels and language-change impact', async () => {
    jest.spyOn(window, 'confirm').mockReturnValue(false);
    await render();
    expect(container.textContent).toContain('Add an existing translation');
    expect(container.textContent).toContain(
      'Choose a post that already exists and assign its language in this translation group.',
    );
    await selectCandidate({
      id: 77,
      title: 'German candidate',
      language: 'de',
      language_name: 'Deutsch',
      flag_url: '/de.svg',
      in_other_group: true,
    });
    await act(async () =>
      setValue(container.querySelectorAll('select')[1], 'en'),
    );
    expect(container.textContent).toContain(
      'Currently Deutsch. Its language will change to English when linked.',
    );
    expect(
      container.querySelector('[aria-label="In another translation group"]'),
    ).not.toBeNull();
  });

  test('prompts and retries with the server confirmation token', async () => {
    api.linkTranslation
      .mockRejectedValueOnce({
        code: 'pwmlang_confirmation_required',
        effects: ['leave_other_group', 'replace_occupied_language'],
        confirmationToken: 'confirmed-state',
      })
      .mockResolvedValueOnce({ translations: { de: 41, en: 77 } });
    jest.spyOn(window, 'confirm').mockReturnValue(true);
    await render();
    await selectCandidate({
      id: 77,
      title: 'Candidate',
      language: '',
      language_name: '',
      flag_url: '',
      in_other_group: true,
    });
    await act(async () =>
      setValue(container.querySelectorAll('select')[1], 'en'),
    );
    const relink = [...container.querySelectorAll('button')].find(
      (item) => item.textContent === 'Add translation',
    );
    await act(async () => relink.click());
    expect(api.linkTranslation).toHaveBeenNthCalledWith(
      1,
      bootstrap,
      77,
      'en',
      '',
    );
    expect(api.linkTranslation).toHaveBeenNthCalledWith(
      2,
      bootstrap,
      77,
      'en',
      'confirmed-state',
    );
    expect(window.confirm).toHaveBeenCalledWith(
      'This post is in another translation group, and this language already has a translation here. Move it to this group and replace the current translation? No post will be deleted.',
    );
    expect(api.getEditorState).toHaveBeenCalledTimes(2);
  });

  test('relinks successfully and discards the endpoint partial shape in favor of a reload', async () => {
    await render();
    await selectCandidate({
      id: 77,
      title: 'Candidate',
      language: 'en',
      language_name: 'English',
      flag_url: '/en.svg',
      in_other_group: false,
    });
    const relink = [...container.querySelectorAll('button')].find(
      (item) => item.textContent === 'Add translation',
    );
    await act(async () => relink.click());
    expect(api.linkTranslation).toHaveBeenCalledWith(bootstrap, 77, 'en', '');
    expect(api.getEditorState).toHaveBeenCalledTimes(2);
  });

  test('represents an ungrouped post as current and never offers unlink or create-self', async () => {
    api.getEditorState.mockResolvedValue({
      ...state,
      grouped: false,
      translations: state.translations,
    });
    await render();
    expect(container.textContent).toContain('Current');
    expect(container.textContent).not.toContain('Create German');
    expect(container.textContent).not.toContain('Remove from translations');
  });

  test('drops an in-flight mutation response after unmount', async () => {
    let resolve;
    api.createTranslation.mockReturnValue(
      new Promise((done) => {
        resolve = done;
      }),
    );
    const navigate = jest.fn();
    await render({ navigate });
    const button = container.querySelector(
      '[aria-label="Create English translation"]',
    );
    act(() => button.click());
    await act(async () => root.unmount());
    await act(async () => resolve({ id: 52 }));
    expect(api.getEditorState).toHaveBeenCalledTimes(1);
    expect(navigate).not.toHaveBeenCalled();
    root = createRoot(container);
  });

  test('has keyboard-operable named controls and no axe violations', async () => {
    await render();
    expect(container.querySelector('aside').getAttribute('aria-label')).toBe(
      'Translations',
    );
    expect(
      [...container.querySelectorAll('section')].map((panel) =>
        panel.getAttribute('aria-label'),
      ),
    ).toEqual(['Languages', 'Post language', 'Advanced']);
    expect(container.querySelectorAll('button').length).toBeGreaterThan(2);
    expect(await axe(container)).toHaveNoViolations();
  });
});

describe('GroupActions asynchronous language options', () => {
  test('selects the first active language when options arrive and preserves it for relinking', async () => {
    const host = document.createElement('div');
    document.body.appendChild(host);
    const groupRoot = createRoot(host);
    const onLink = jest.fn();
    const props = {
      translations: [],
      grouped: false,
      disabled: false,
      onUnlink: jest.fn(),
      onLink,
      onSearch: jest.fn().mockResolvedValue([
        {
          id: 88,
          title: 'Candidate',
          language: '',
          language_name: '',
          flag_url: '',
          in_other_group: false,
        },
      ]),
    };
    await act(async () =>
      groupRoot.render(<GroupActions {...props} languages={[]} />),
    );
    await act(async () =>
      groupRoot.render(
        <GroupActions
          {...props}
          languages={[
            { code: 'de', native_name: 'Deutsch' },
            { code: 'en', native_name: 'English' },
          ]}
        />,
      ),
    );
    jest.useFakeTimers();
    await act(async () => setValue(host.querySelector('input'), 'Candidate'));
    await act(async () => {
      jest.advanceTimersByTime(250);
      await Promise.resolve();
    });
    jest.useRealTimers();
    await act(async () => host.querySelector('.candidate-option').click());
    const submit = [...host.querySelectorAll('button')].find(
      (item) => item.textContent === 'Add translation',
    );
    await act(async () => submit.click());
    expect(onLink).toHaveBeenCalledWith(88, 'de');
    await act(async () => groupRoot.unmount());
    host.remove();
  });
});

describe('editor plugin registration', () => {
  beforeEach(() => registerPlugin.mockClear());

  test.each([
    ['missing bootstrap', undefined],
    ['disabled post type', { ...bootstrap, enabled: false }],
    ['classic editor', { ...bootstrap, enabled: false, editor: 'classic' }],
  ])('does not register for %s', (label, value) => {
    expect(registerEditorPlugin(value)).toBe(false);
    expect(registerPlugin).not.toHaveBeenCalled();
  });

  test('registers only for an enabled block-editor post', () => {
    expect(registerEditorPlugin({ ...bootstrap, enabled: true })).toBe(true);
    expect(registerPlugin).toHaveBeenCalledWith(
      'pwmlang-translations',
      expect.objectContaining({ render: expect.any(Function) }),
    );
  });
});
