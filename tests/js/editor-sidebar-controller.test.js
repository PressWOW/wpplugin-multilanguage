import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { useTranslationSidebarController } from '../../src/js/editor/useTranslationSidebarController';

jest.mock(
  '@wordpress/i18n',
  () => ({
    __: (text) => text,
    sprintf: (pattern, value) => pattern.replace('%d', value),
  }),
  { virtual: true },
);

global.IS_REACT_ACT_ENVIRONMENT = true;
const bootstrap = { postId: 41, editUrlTemplate: '/post/{id}' };
const payload = (language) => ({
  language,
  grouped: false,
  languages: [{ code: language, native_name: language.toUpperCase() }],
  translations: [],
});

describe('useTranslationSidebarController', () => {
  let host;
  let root;
  let latest;
  let api;
  const Harness = (props) => {
    latest = useTranslationSidebarController(props);
    return null;
  };

  beforeEach(() => {
    host = document.createElement('div');
    root = createRoot(host);
    api = {
      getEditorState: jest.fn().mockResolvedValue(payload('de')),
      changeLanguage: jest.fn().mockResolvedValue({}),
      createTranslation: jest.fn().mockResolvedValue({ id: 52 }),
      unlinkTranslation: jest.fn().mockResolvedValue({}),
      linkTranslation: jest.fn().mockResolvedValue({}),
    };
  });

  afterEach(async () => {
    if (root) {
      await act(async () => root.unmount());
    }
  });

  async function render(overrides = {}) {
    await act(async () =>
      root.render(
        <Harness
          bootstrap={bootstrap}
          apiClient={api}
          navigate={jest.fn()}
          saveEditor={jest.fn().mockResolvedValue()}
          confirmAction={jest.fn()}
          {...overrides}
        />,
      ),
    );
  }

  test('aborts the initial load when unmounted', async () => {
    let signal;
    api.getEditorState.mockImplementation((ignored, nextSignal) => {
      signal = nextSignal;
      return new Promise(() => {});
    });
    await render();
    await act(async () => root.unmount());
    root = null;
    expect(signal.aborted).toBe(true);
  });

  test('suppresses stale loads', async () => {
    const resolvers = [];
    api.getEditorState.mockImplementation(
      () => new Promise((resolve) => resolvers.push(resolve)),
    );
    await render();
    act(() => {
      void latest.actions.reload();
    });
    await act(async () => resolvers[1](payload('en')));
    await act(async () => resolvers[0](payload('de')));
    expect(latest.state.language).toBe('en');
  });

  test('drops a successful load response that resolves after unmount', async () => {
    let resolveLoad;
    api.getEditorState.mockReturnValue(
      new Promise((resolve) => {
        resolveLoad = resolve;
      }),
    );
    await render();
    const snapshot = latest;
    await act(async () => root.unmount());
    root = null;
    await act(async () => resolveLoad(payload('en')));
    expect(latest).toBe(snapshot);
  });

  test('drops a failed load response that rejects after unmount', async () => {
    let rejectLoad;
    api.getEditorState.mockReturnValue(
      new Promise((resolve, reject) => {
        rejectLoad = reject;
      }),
    );
    await render();
    const snapshot = latest;
    await act(async () => root.unmount());
    root = null;
    await act(async () => rejectLoad({ message: 'late failure' }));
    expect(latest).toBe(snapshot);
  });

  test('serializes mutations, saves, reloads, navigates, and clears success', async () => {
    let finish;
    const saveEditor = jest.fn().mockResolvedValue();
    api.createTranslation.mockReturnValue(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const navigate = jest.fn();
    await render({ saveEditor, navigate });
    act(() => {
      void latest.actions.createTranslation('en');
      void latest.actions.unlinkTranslation();
    });
    expect(saveEditor).toHaveBeenCalledTimes(1);
    expect(api.unlinkTranslation).not.toHaveBeenCalled();
    await act(async () => finish({ id: 52 }));
    expect(navigate).toHaveBeenCalledWith('/post/52');
    expect(latest.state.success).toBe('Translations updated.');
    act(() => latest.actions.clearSuccess());
    expect(latest.state.success).toBeNull();
  });

  test('opens the durable source after mutating a promoted auto-draft', async () => {
    const navigate = jest.fn();
    await render({
      navigate,
      saveEditor: jest.fn().mockResolvedValue({ promoted: true }),
    });
    await act(async () => latest.actions.changeLanguage());
    expect(navigate).toHaveBeenCalledWith('/post/41');
  });

  test('reports save failures and retries exact confirmed effects with a token', async () => {
    const saveError = { message: 'save failed' };
    await render({
      saveEditor: jest.fn().mockRejectedValue(saveError),
    });
    await act(async () => latest.actions.unlinkTranslation());
    expect(latest.state.error).toBe(saveError);
    act(() => latest.actions.clearError());
    expect(latest.state.error).toBeNull();

    api.linkTranslation
      .mockRejectedValueOnce({
        code: 'pwmlang_confirmation_required',
        effects: ['replace_occupied_language'],
        confirmationToken: 'token-one',
      })
      .mockResolvedValueOnce({});
    const confirmAction = jest.fn().mockReturnValue(true);
    await act(async () => root.unmount());
    root = createRoot(host);
    await render({ confirmAction });
    await act(async () => latest.actions.linkTranslation(52, 'en'));
    expect(api.linkTranslation).toHaveBeenNthCalledWith(
      2,
      bootstrap,
      52,
      'en',
      'token-one',
    );
    expect(confirmAction).toHaveBeenCalledWith(
      'This language already has a translation. Replace it in this group? No post will be deleted.',
    );
  });

  test('requires a fresh confirmation when locked participants change', async () => {
    api.linkTranslation
      .mockRejectedValueOnce({
        code: 'pwmlang_confirmation_required',
        effects: ['leave_other_group'],
        confirmationToken: 'first-token',
      })
      .mockRejectedValueOnce({
        code: 'pwmlang_confirmation_required',
        effects: ['leave_other_group', 'replace_occupied_language'],
        confirmationToken: 'fresh-token',
      })
      .mockResolvedValueOnce({});
    const confirmAction = jest.fn().mockReturnValue(true);
    await render({ confirmAction });
    await act(async () => latest.actions.linkTranslation(52, 'en'));
    expect(confirmAction).toHaveBeenCalledTimes(2);
    expect(api.linkTranslation).toHaveBeenNthCalledWith(
      3,
      bootstrap,
      52,
      'en',
      'fresh-token',
    );
  });

  test('cancelling confirmation neither reloads nor reports mutation success', async () => {
    api.linkTranslation.mockRejectedValueOnce({
      code: 'pwmlang_confirmation_required',
      effects: ['leave_other_group'],
      confirmationToken: 'token',
    });
    await render({ confirmAction: jest.fn().mockReturnValue(false) });
    await act(async () => latest.actions.linkTranslation(52, 'en'));
    expect(api.getEditorState).toHaveBeenCalledTimes(1);
    expect(latest.state.saving).toBe(false);
    expect(latest.state.success).toBeNull();
    expect(latest.state.error).toBeNull();
  });

  test('reports an authoritative reload failure without mutation success', async () => {
    const reloadError = { message: 'reload failed' };
    api.getEditorState
      .mockResolvedValueOnce(payload('de'))
      .mockRejectedValueOnce(reloadError);
    await render();
    await act(async () => latest.actions.unlinkTranslation());
    expect(latest.state.error).toBe(reloadError);
    expect(latest.state.success).toBeNull();
  });
});
