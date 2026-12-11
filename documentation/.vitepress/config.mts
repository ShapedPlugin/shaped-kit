import { defineConfig } from 'vitepress'

export default defineConfig({
	base: '/shaped-kit/docs/',
	title: 'Shaped Kit Documentation',
	description: 'Documentation for Shaped Kit and its MCP product modules.',
	cleanUrls: false,
	themeConfig: {
		siteTitle: 'Shaped Kit',
		nav: [
			{ text: 'Shaped Kit', link: '/kit/' },
			{ text: 'Real Testimonials', link: '/testimonials/' },
			{ text: 'Developers', link: '/developers/' },
		],
		sidebar: {
			'/kit/': [
				{
					text: 'Shaped Kit',
					items: [
						{ text: 'Introduction', link: '/kit/' },
						{ text: 'Requirements', link: '/kit/requirements' },
						{ text: 'Installation', link: '/kit/installation' },
						{ text: 'Dashboard', link: '/kit/dashboard' },
						{ text: 'Connecting AI Apps', link: '/kit/connections' },
						{ text: 'Security', link: '/kit/security' },
						{ text: 'OAuth', link: '/kit/oauth' },
						{ text: 'Activity Log', link: '/kit/activity-log' },
						{ text: 'Products and Store', link: '/kit/store' },
						{ text: 'Troubleshooting', link: '/kit/troubleshooting' },
						{ text: 'FAQ and Uninstall', link: '/kit/faq' },
					],
				},
			],
			'/testimonials/': [
				{
					text: 'Real Testimonials MCP',
					items: [
						{ text: 'Overview', link: '/testimonials/' },
						{ text: 'Tools', link: '/testimonials/tools' },
						{ text: 'Tool Lifecycle', link: '/testimonials/lifecycle' },
						{ text: 'Kit Integration', link: '/testimonials/kit-integration' },
						{ text: 'Examples', link: '/testimonials/examples' },
					],
				},
			],
			'/developers/': [
				{
					text: 'Developers',
					items: [
						{ text: 'Extension Overview', link: '/developers/' },
						{ text: 'REST API', link: '/developers/rest-api' },
						{ text: 'Product Module', link: '/developers/product-module' },
					],
				},
			],
		},
			socialLinks: [],
	},
})
