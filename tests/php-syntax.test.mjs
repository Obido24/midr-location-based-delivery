import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import PhpParser from 'php-parser';

const pluginDir = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const parser = new PhpParser.Engine( {
	parser: { php7: true, suppressErrors: false },
	ast: { withPositions: true },
} );

function phpFiles( directory ) {
	return fs.readdirSync( directory, { withFileTypes: true } ).flatMap( ( entry ) => {
		const absolute = path.join( directory, entry.name );
		if ( entry.isDirectory() && entry.name !== 'tests' && entry.name !== 'node_modules' ) {
			return phpFiles( absolute );
		}
		return entry.isFile() && entry.name.endsWith( '.php' ) ? [ absolute ] : [];
	} );
}

test( 'all production PHP parses as PHP 7-compatible syntax', () => {
	const files = phpFiles( pluginDir );
	assert.ok( files.length >= 7 );
	for ( const file of files ) {
		assert.doesNotThrow( () => parser.parseCode( fs.readFileSync( file, 'utf8' ), file ), path.relative( pluginDir, file ) );
	}
} );
