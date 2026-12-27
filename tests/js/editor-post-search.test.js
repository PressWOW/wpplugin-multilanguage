import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { PostSearchControl } from '../../src/js/editor/PostSearchControl';

jest.mock(
  '@wordpress/components',
  () => ({
    ComboboxControl: ({
      label,
      options,
      onFilterValueChange,
      onChange,
      isLoading,
      __experimentalRenderItem,
    }) => (
      <div>
        <label>
          {label}
          <input
            aria-label={label}
            aria-busy={isLoading || undefined}
            onChange={(event) => onFilterValueChange(event.target.value)}
          />
        </label>
        {options.map((item) => (
          <button
            type="button"
            key={item.value}
            onClick={() => onChange(item.value)}
          >
            {__experimentalRenderItem({ item })}
          </button>
        ))}
      </div>
    ),
  }),
  { virtual: true },
);

jest.mock('@wordpress/i18n', () => ({ __: (text) => text }), { virtual: true });

global.IS_REACT_ACT_ENVIRONMENT = true;

const setInput = (input, value) => {
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(
    input,
    value,
  );
  input.dispatchEvent(new Event('input', { bubbles: true }));
  input.dispatchEvent(new Event('change', { bubbles: true }));
};

const candidate = (id, title, overrides = {}) => ({
  id,
  title,
  language: 'de',
  language_name: 'Deutsch',
  flag_url: '/de.svg',
  in_other_group: false,
  ...overrides,
});

describe('PostSearchControl', () => {
  let host;
  let root;

  beforeEach(() => {
    jest.useFakeTimers();
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
  });

  afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
    jest.useRealTimers();
  });

  test('does not search initially, debounces, bounds input, and renders state icons', async () => {
    const onSearch = jest
      .fn()
      .mockResolvedValue([candidate(52, 'Result', { in_other_group: true })]);
    await act(async () =>
      root.render(
        <PostSearchControl
          value={null}
          onChange={jest.fn()}
          onSearch={onSearch}
        />,
      ),
    );
    expect(onSearch).not.toHaveBeenCalled();

    await act(async () =>
      setInput(host.querySelector('input'), 'x'.repeat(120)),
    );
    jest.advanceTimersByTime(249);
    expect(onSearch).not.toHaveBeenCalled();
    await act(async () => {
      jest.advanceTimersByTime(1);
      await Promise.resolve();
    });
    expect(onSearch.mock.calls[0][0]).toHaveLength(100);
    expect(host.textContent).toContain('Result');
    expect(host.querySelector('img[src="/de.svg"]')).not.toBeNull();
    expect(
      host.querySelector('[aria-label="In another translation group"]'),
    ).not.toBeNull();
  });

  test('aborts immediately and prevents stale results during the next debounce', async () => {
    let resolveOld;
    const oldRequest = new Promise((resolve) => {
      resolveOld = resolve;
    });
    const onSearch = jest
      .fn()
      .mockReturnValueOnce(oldRequest)
      .mockResolvedValueOnce([candidate(53, 'New result')]);
    await act(async () =>
      root.render(
        <PostSearchControl
          value={null}
          onChange={jest.fn()}
          onSearch={onSearch}
        />,
      ),
    );
    const input = host.querySelector('input');
    await act(async () => setInput(input, 'old'));
    await act(async () => jest.advanceTimersByTime(250));
    const firstSignal = onSearch.mock.calls[0][1];

    await act(async () => setInput(input, 'new'));
    expect(firstSignal.aborted).toBe(true);
    await act(async () => resolveOld([candidate(52, 'Old result')]));
    expect(host.textContent).not.toContain('Old result');

    await act(async () => {
      jest.advanceTimersByTime(250);
      await Promise.resolve();
    });
    expect(host.textContent).toContain('New result');
  });

  test('clears a selected candidate as soon as the editor changes the query', async () => {
    const selected = candidate(52, 'Selected post');
    const onChange = jest.fn();
    await act(async () =>
      root.render(
        <PostSearchControl
          value={selected}
          onChange={onChange}
          onSearch={jest.fn().mockResolvedValue([])}
        />,
      ),
    );
    await act(async () => setInput(host.querySelector('input'), 'different'));
    expect(onChange).toHaveBeenCalledWith(null);
  });

  test('announces empty and failed searches without retaining results', async () => {
    const onSearch = jest
      .fn()
      .mockResolvedValueOnce([])
      .mockRejectedValueOnce(new Error('network'));
    await act(async () =>
      root.render(
        <PostSearchControl
          value={null}
          onChange={jest.fn()}
          onSearch={onSearch}
        />,
      ),
    );
    const input = host.querySelector('input');
    await act(async () => setInput(input, 'empty'));
    await act(async () => {
      jest.advanceTimersByTime(250);
      await Promise.resolve();
    });
    expect(host.querySelector('[role="status"]').textContent).toBe(
      'No posts found.',
    );

    await act(async () => setInput(input, 'failure'));
    await act(async () => {
      jest.advanceTimersByTime(250);
      await Promise.resolve();
    });
    expect(host.querySelector('[role="status"]').textContent).toBe(
      'Posts could not be loaded. Try again.',
    );
  });
});
