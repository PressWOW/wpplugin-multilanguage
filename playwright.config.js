const baseConfig = require( '@wordpress/scripts/config/playwright.config' );

const managed = process.env.PRESSWOW_E2E_MANAGED_WP_ENV === '1';
const selectedProject = process.env.PRESSWOW_E2E_PROJECT || 'primary';
const projectDefaults = {
	primary: {
		baseURL: process.env.WP_BASE_URL || 'http://localhost:8999',
		config: '.wp-env.test.json',
		port: 8999,
	},
	subdirectory: {
		baseURL: process.env.WP_BASE_URL || 'http://localhost:9009',
		config: '.wp-env.subdirectory.json',
		port: 9009,
	},
};
const active = projectDefaults[ selectedProject ] || projectDefaults.primary;

module.exports = {
	...baseConfig,
	testDir: './tests/e2e',
	outputDir: './artifacts/playwright',
	fullyParallel: false,
	workers: 1,
	retries: process.env.CI ? 1 : 0,
	reporter: process.env.CI
		? [
				[ 'line' ],
				[
					'html',
					{
						open: 'never',
						outputFolder: 'artifacts/playwright-report',
					},
				],
			]
		: [ [ 'line' ] ],
	webServer: managed
		? undefined
		: {
				...baseConfig.webServer,
				command: `pnpm run wp-env --config=${ active.config } start --update`,
				port: active.port,
				reuseExistingServer: true,
				timeout: 180000,
			},
	projects: [
		{
			name: selectedProject,
			...( selectedProject === 'subdirectory'
				? { testMatch: /subdirectory\.spec\.js$/ }
				: { testIgnore: /subdirectory\.spec\.js$/ } ),
			use: {
				...baseConfig.use,
				baseURL: active.baseURL,
			},
		},
	],
	use: {
		...baseConfig.use,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		video: 'retain-on-failure',
	},
};
