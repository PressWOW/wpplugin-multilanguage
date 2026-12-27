import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { CurrentPostPanel } from '../../src/js/editor/CurrentPostPanel';
import { LanguagesPanel } from '../../src/js/editor/LanguagesPanel';
import { Notices } from '../../src/js/editor/Notices';
import { TranslationGroupPanel } from '../../src/js/editor/TranslationGroupPanel';

jest.mock(
  '@wordpress/components',
  () => {
    const Button = ({ children, isBusy, ...props }) => (
      <button aria-busy={isBusy || undefined} {...props}>
        {children}
      </button>
    );
    const PanelBody = ({ children, title }) => (
      <section aria-label={title}>{children}</section>
    );
    const SelectControl = ({
      label,
      options,
      __nextHasNoMarginBottom,
      ...props
    }) => (
      <label>
        {label}
        <select {...props}>
          {options.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </select>
      </label>
    );
    const TextControl = ({ label, __nextHasNoMarginBottom, ...props }) => (
      <label>
        {label}
        <input {...props} />
      </label>
    );
    const Notice = ({ children }) => <div>{children}</div>;
    const ComboboxControl = ({
      label,
      options,
      onFilterValueChange,
      onChange,
      disabled,
      __experimentalRenderItem,
    }) => (
      <label>
        {label}
        <input
          role="combobox"
          aria-expanded="false"
          aria-controls="candidate-options"
          disabled={disabled}
          onChange={(event) => onFilterValueChange(event.target.value)}
        />
        <span id="candidate-options">
          {options.map((item) => (
            <button
              key={item.value}
              type="button"
              onClick={() => onChange(item.value)}
            >
              {__experimentalRenderItem({ item })}
            </button>
          ))}
        </span>
      </label>
    );
    return {
      Button,
      ComboboxControl,
      Notice,
      PanelBody,
      SelectControl,
      TextControl,
    };
  },
  { virtual: true },
);
jest.mock(
  '@wordpress/i18n',
  () => ({
    __: (text) => text,
    sprintf: (pattern, ...values) =>
      values.reduce(
        (output, value) => output.replace(/%\d?\$?[ds]/, value),
        pattern,
      ),
  }),
  { virtual: true },
);

global.IS_REACT_ACT_ENVIRONMENT = true;

test('panels expose labels, named keyboard controls, busy state, and announced notices', async () => {
  const host = document.createElement('div');
  document.body.appendChild(host);
  const root = createRoot(host);
  const language = { code: 'de', native_name: 'Deutsch' };
  const model = {
    displayLanguages: [language],
    translationMap: new Map(),
    selectedLanguage: 'de',
    writableLanguages: [language],
    languageOptions: [{ label: 'Deutsch', value: 'de' }],
  };
  await act(async () =>
    root.render(
      <>
        <Notices
          error={{ message: 'Request failed' }}
          onDismissError={jest.fn()}
        />
        <LanguagesPanel
          model={model}
          currentId={41}
          disabled
          onCreate={jest.fn()}
        />
        <CurrentPostPanel
          model={model}
          currentLanguage="en"
          disabled
          onSelect={jest.fn()}
          onChange={jest.fn()}
        />
        <TranslationGroupPanel
          languages={[language]}
          translations={[]}
          grouped={false}
          disabled
          onUnlink={jest.fn()}
          onLink={jest.fn()}
          onSearch={jest.fn().mockResolvedValue([])}
        />
      </>,
    ),
  );
  expect(
    [...host.querySelectorAll('section')].map((item) =>
      item.getAttribute('aria-label'),
    ),
  ).toEqual(['Languages', 'Post language', 'Advanced']);
  expect(
    [...host.querySelectorAll('label')].map((item) => item.textContent),
  ).toEqual(
    expect.arrayContaining([
      expect.stringContaining('Language'),
      expect.stringContaining('Post'),
      expect.stringContaining('Translation language'),
    ]),
  );
  expect(
    [...host.querySelectorAll('button, select, input')].every(
      (control) => control.disabled,
    ),
  ).toBe(true);
  expect(host.querySelector('[aria-busy="true"]')).not.toBeNull();
  expect(host.querySelector('[role="alert"]').textContent).toContain(
    'Request failed',
  );
  expect(document.activeElement).toBe(host.querySelector('[role="alert"]'));

  await act(async () =>
    root.render(
      <>
        <LanguagesPanel
          model={model}
          currentId={41}
          disabled={false}
          onCreate={jest.fn()}
        />
        <CurrentPostPanel
          model={model}
          currentLanguage="en"
          disabled={false}
          onSelect={jest.fn()}
          onChange={jest.fn()}
        />
        <TranslationGroupPanel
          languages={[language]}
          translations={[]}
          grouped={false}
          disabled={false}
          onUnlink={jest.fn()}
          onLink={jest.fn()}
          onSearch={jest.fn().mockResolvedValue([])}
        />
      </>,
    ),
  );
  const expectedTabOrder = [
    'Create Deutsch translation',
    'Language',
    'Change language',
    'Post',
    'Translation language',
  ];
  const getControlName = (control) =>
    control.getAttribute('aria-label') ||
    control.closest('label')?.firstChild?.textContent ||
    control.textContent;
  const tab = () => {
    const controls = [
      ...host.querySelectorAll(
        'button:not([disabled]), select:not([disabled]), input:not([disabled])',
      ),
    ];
    const currentIndex = controls.indexOf(document.activeElement);
    document.activeElement.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }),
    );
    controls[currentIndex + 1].focus();
    return document.activeElement;
  };
  document.activeElement.blur();
  const reached = expectedTabOrder.map(() => getControlName(tab()));
  expect(reached).toEqual(expectedTabOrder);
  await act(async () => root.unmount());
  host.remove();
});
