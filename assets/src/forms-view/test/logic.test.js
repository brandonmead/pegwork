/**
 * External dependencies
 */
import { describe, expect, it, vi } from 'vitest';

/**
 * Internal dependencies
 */
import {
	castValue,
	debounce,
	fileHints,
	firstErrorStep,
	hint,
	hints,
	isRequired,
	isWebAddress,
	parseConfig,
	progressText,
	stepOf,
	wordCountText,
	wordLimits,
} from '../logic';

// The shape PegworkForms\View::config() writes for the E2E Submit a project form (abridged).
const raw = JSON.stringify( {
	items: [
		{
			key: 'name',
			type: 'text',
			label: 'Name',
			control: 'p-name',
			required: true,
			bound: true,
		},
		{
			key: 'description',
			type: 'textarea',
			label: 'Description',
			control: 'p-description',
			required: true,
			bound: true,
			validate: { min_words: 50, max_words: 300 },
		},
		{
			key: 'sifg_impact',
			type: 'select',
			label: 'Impact categories',
			control: 'p-sifg_impact-0',
			group: true,
			multiple: true,
			bound: true,
		},
		{
			key: 'needs_volunteers',
			type: 'boolean',
			label: 'Needs volunteers',
			control: 'p-needs_volunteers',
			bound: true,
		},
		{
			key: 'volunteer_link',
			type: 'url',
			label: 'Volunteer link',
			control: 'p-volunteer_link',
			bound: true,
			show_when: { field: 'needs_volunteers', equals: true },
			required_when: { field: 'needs_volunteers', equals: true },
			help: '',
		},
		{
			key: 'age',
			type: 'number',
			label: 'Age',
			control: 'p-age',
			validate: { min: 18 },
		},
		{
			key: 'contact_email',
			type: 'email',
			label: 'Contact email',
			control: 'p-contact_email',
			required: true,
			bound: true,
		},
		{
			key: 'consent',
			type: 'boolean',
			label: 'I agree',
			control: 'p-consent',
			required: true,
		},
	],
	steps: [
		{
			label: 'Your project',
			items: [ 'name', 'description', 'sifg_impact' ],
		},
		{
			label: 'Links',
			items: [ 'needs_volunteers', 'volunteer_link', 'age', 'ghost' ],
		},
		{ label: 'Contact', items: [ 'contact_email', 'consent' ] },
	],
} );

const config = parseConfig( raw );
const item = ( key ) => config.items.find( ( i ) => i.key === key );

describe( 'parseConfig', () => {
	it( 'reads items with defaults and steps with known keys only', () => {
		expect( config.items ).toHaveLength( 8 );
		expect( item( 'name' ) ).toEqual( {
			key: 'name',
			type: 'text',
			label: 'Name',
			control: 'p-name',
			group: false,
			multiple: false,
			required: true,
			bound: true,
			show_when: null,
			required_when: null,
			help: null,
			validate: {},
			max_size: null,
		} );
		expect( item( 'volunteer_link' ).show_when ).toEqual( {
			field: 'needs_volunteers',
			equals: true,
		} );
		expect( item( 'volunteer_link' ).help ).toBe( '' );
		expect( item( 'age' ).validate ).toEqual( { min: 18 } );
		expect( config.steps.map( ( s ) => s.label ) ).toEqual( [
			'Your project',
			'Links',
			'Contact',
		] );
		expect( config.steps[ 1 ].items ).toEqual( [
			'needs_volunteers',
			'volunteer_link',
			'age',
		] );
	} );

	it( 'rejects what it cannot use', () => {
		expect( parseConfig( '{nope' ) ).toBeNull();
		expect( parseConfig( '{}' ) ).toBeNull();
		expect( parseConfig( undefined ) ).toBeNull();
		expect(
			parseConfig( JSON.stringify( { items: [ { key: 'x' }, null ] } ) )
				.items
		).toEqual( [] );
		expect( parseConfig( JSON.stringify( { items: [] } ) ).steps ).toEqual(
			[]
		);
	} );
} );

describe( 'castValue', () => {
	it( 'casts like the server sanitizes', () => {
		expect( castValue( item( 'needs_volunteers' ), true ) ).toBe( true );
		expect( castValue( item( 'needs_volunteers' ), '1' ) ).toBe( false );
		expect( castValue( item( 'sifg_impact' ), [ 'sdg-06' ] ) ).toEqual( [
			'sdg-06',
		] );
		expect( castValue( item( 'sifg_impact' ), '' ) ).toEqual( [] );
		expect( castValue( item( 'age' ), ' 21 ' ) ).toBe( 21 );
		expect( castValue( item( 'age' ), 'old' ) ).toBe( '' );
		expect( castValue( item( 'name' ), '  River  ' ) ).toBe( 'River' );
		expect( castValue( item( 'description' ), ' a\n' ) ).toBe( ' a\n' );
	} );
} );

describe( 'hints', () => {
	const words = ( n ) => Array( n ).fill( 'word' ).join( ' ' );
	const values = {
		name: '',
		description: words( 2 ),
		sifg_impact: [],
		needs_volunteers: true,
		volunteer_link: '',
		age: 12,
		contact_email: 'ada@example',
		consent: false,
	};

	it( 'gives the server messages', () => {
		expect(
			Object.fromEntries( hints( config.items, values, {} ) )
		).toEqual( {
			name: 'Name is required.',
			description: 'Description must be at least 50 words (it has 2).',
			volunteer_link: 'Volunteer link is required.',
			age: 'Age must be at least 18.',
			contact_email:
				'Enter Contact email as an email address, like name@example.com.',
			consent: 'Check the box to confirm: I agree',
		} );
	} );

	it( 'skips hidden items and honours required_when', () => {
		const found = hints(
			config.items,
			{ ...values, needs_volunteers: false },
			{ volunteer_link: false }
		);
		expect( found.has( 'volunteer_link' ) ).toBe( false );
		expect(
			hint( item( 'volunteer_link' ), {
				volunteer_link: '',
				needs_volunteers: false,
			} )
		).toBeNull();
	} );

	it( 'passes valid values', () => {
		expect(
			hint( item( 'description' ), { description: words( 50 ) } )
		).toBeNull();
		expect(
			hint( item( 'description' ), { description: words( 301 ) } )
		).toBe( 'Description must be at most 300 words (it has 301).' );
		expect(
			hint( item( 'contact_email' ), {
				contact_email: 'ada@example.org',
			} )
		).toBeNull();
		expect( hint( item( 'consent' ), { consent: true } ) ).toBeNull();
		expect( hint( item( 'age' ), { age: '' } ) ).toBeNull();
		expect( hint( item( 'age' ), { age: 18 } ) ).toBeNull();
	} );

	it( 'tells not-a-number from empty', () => {
		expect( hint( item( 'age' ), { age: '' }, { age: 'old' } ) ).toBe(
			'Age must be a number.'
		);
	} );

	it( 'leaves a bound checkbox to the server', () => {
		const bound = { ...item( 'consent' ), bound: true };
		expect( hint( bound, { consent: false } ) ).toBeNull();
	} );

	it( 'accepts a URL without a scheme (the server adds https)', () => {
		expect(
			hint( item( 'volunteer_link' ), {
				volunteer_link: 'example.org/join',
				needs_volunteers: true,
			} )
		).toBeNull();
	} );

	it( 'counts length in characters, not UTF-16 units', () => {
		const short = parseConfig(
			JSON.stringify( {
				items: [
					{
						key: 't',
						label: 'T',
						control: 'c',
						validate: { max_length: 2 },
					},
				],
			} )
		).items[ 0 ];
		expect( hint( short, { t: '😀😀' } ) ).toBeNull();
		expect( hint( short, { t: '😀😀😀' } ) ).toBe(
			'T must be at most 2 characters.'
		);
	} );
} );

describe( 'steps', () => {
	it( 'finds the step of a key and the first step with an error', () => {
		expect( stepOf( config.steps, 'consent' ) ).toBe( 2 );
		expect( stepOf( config.steps, 'nope' ) ).toBe( -1 );
		expect(
			firstErrorStep( config.steps, [ 'consent', 'volunteer_link' ] )
		).toBe( 1 );
		expect( firstErrorStep( config.steps, [] ) ).toBe( 0 );
		expect(
			firstErrorStep(
				config.steps,
				new Map( [ [ 'nope', 'x' ] ] ).keys()
			)
		).toBe( 0 );
	} );

	it( 'announces progress without repeating the step heading', () => {
		expect( progressText( 1, 3 ) ).toBe( 'Step 2 of 3' );
	} );
} );

describe( 'conditional required', () => {
	it( 'is required while required_when holds', () => {
		const link = item( 'volunteer_link' );
		expect( isRequired( link, { needs_volunteers: true } ) ).toBe( true );
		expect( isRequired( link, { needs_volunteers: false } ) ).toBe( false );
		expect( isRequired( item( 'name' ), {} ) ).toBe( true );
		expect( isRequired( item( 'age' ), {} ) ).toBe( false );
	} );
} );

describe( 'web addresses', () => {
	it( 'accepts what the server accepts', () => {
		for ( const ok of [
			'https://example.org',
			'http://example.org/path?q=1#x',
			'example.org',
			'sub.example.co.uk/page',
			'http://192.0.2.4:8080/x',
			'https://bücher.de',
		] ) {
			expect( [ ok, isWebAddress( ok ) ] ).toEqual( [ ok, true ] );
		}
	} );

	it( 'rejects what is not a web address', () => {
		for ( const bad of [
			'not a url',
			'https://',
			'https://localhost/',
			'example',
			'ftp://example.org',
			'javascript:alert(1)',
			'https://user:pw@example.org',
			'https://example.123',
		] ) {
			expect( [ bad, isWebAddress( bad ) ] ).toEqual( [ bad, false ] );
		}
	} );

	it( 'hints for a bad URL', () => {
		expect(
			hint( item( 'volunteer_link' ), {
				needs_volunteers: true,
				volunteer_link: 'not a url',
			} )
		).toBe(
			'Enter Volunteer link as a web address, like https://example.org.'
		);
		expect(
			hint( item( 'volunteer_link' ), {
				needs_volunteers: true,
				volunteer_link: 'riverwatch.example.org/join',
			} )
		).toBeNull();
	} );
} );

describe( 'word counter', () => {
	it( 'reads limits and words the count like the editor panel', () => {
		expect( wordLimits( item( 'description' ) ) ).toEqual( {
			min: 50,
			max: 300,
		} );
		expect( wordLimits( item( 'name' ) ) ).toBeNull();
		expect( wordCountText( 12, { min: 50, max: 300 } ) ).toBe(
			'12 words (50 to 300)'
		);
		expect( wordCountText( 1, { min: 5, max: null } ) ).toBe(
			'1 word (at least 5)'
		);
		expect( wordCountText( 7, { min: null, max: 10 } ) ).toBe(
			'7 words (up to 10)'
		);
	} );

	it( 'debounces', () => {
		vi.useFakeTimers();
		const fn = vi.fn();
		const debounced = debounce( fn, 600 );
		debounced( 1 );
		debounced( 2 );
		vi.advanceTimersByTime( 599 );
		expect( fn ).not.toHaveBeenCalled();
		vi.advanceTimersByTime( 1 );
		expect( fn ).toHaveBeenCalledTimes( 1 );
		expect( fn ).toHaveBeenCalledWith( 2 );
		vi.useRealTimers();
	} );
} );

describe( 'file sizes', () => {
	const files = parseConfig(
		JSON.stringify( {
			items: [
				{
					key: 'doc',
					type: 'file',
					label: 'Document',
					control: 'p-doc',
					max_size: { bytes: 1048576, text: '1 MB' },
				},
				{
					key: 'photo',
					type: 'file',
					label: 'Photo',
					control: 'p-photo',
					max_size: { bytes: 2097152, text: '2 MB' },
				},
				{ key: 'note', type: 'text', label: 'Note', control: 'p-note' },
			],
			max_post: { bytes: 3000000, text: '2.9 MB' },
		} )
	);
	const [ doc, photo, note ] = files.items;

	it( 'reads the limits', () => {
		expect( doc.max_size ).toEqual( { bytes: 1048576, text: '1 MB' } );
		expect( note.max_size ).toBeNull();
		expect( files.max_post ).toEqual( { bytes: 3000000, text: '2.9 MB' } );
		expect( parseConfig( raw ).max_post ).toBeNull();
		expect(
			parseConfig(
				JSON.stringify( {
					items: [],
					max_post: { bytes: 'x', text: 1 },
				} )
			).max_post
		).toBeNull();
	} );

	it( 'flags a file over its own limit with the server message', () => {
		expect( [
			...fileHints(
				files.items,
				{ doc: 1048577, photo: 10 },
				{},
				files.max_post
			),
		] ).toEqual( [
			[
				'doc',
				'The file for Document is too large. Choose a file up to 1 MB.',
			],
		] );
		expect(
			fileHints( files.items, { doc: 1048576 }, {}, files.max_post ).size
		).toBe( 0 );
	} );

	it( 'flags files too large to send together on the first chosen file', () => {
		const sizes = { doc: 1000000, photo: 2000001 };
		expect( [
			...fileHints( files.items, sizes, {}, files.max_post ),
		] ).toEqual( [
			[
				'doc',
				'Your files are too large to send together, so nothing was sent. The limit is 2.9 MB in total. Choose smaller files and send the form again.',
			],
		] );
		// Checking one step: the message goes to a chosen file on it.
		expect( [
			...fileHints( [ photo ], sizes, {}, files.max_post ).keys(),
		] ).toEqual( [ 'photo' ] );
		expect( fileHints( [ note ], sizes, {}, files.max_post ).size ).toBe(
			0
		);
		expect( fileHints( files.items, sizes, {}, null ).size ).toBe( 0 );
	} );

	it( 'skips hidden items and items without a file', () => {
		expect(
			fileHints(
				files.items,
				{ doc: 5000000, photo: 2000001 },
				{ doc: false },
				files.max_post
			).size
		).toBe( 0 );
		expect( fileHints( files.items, {}, {}, files.max_post ).size ).toBe(
			0
		);
	} );
} );
