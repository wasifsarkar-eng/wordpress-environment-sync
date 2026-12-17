<?php
/** Serialization-aware byte parser. Never instantiates PHP objects. @package WES */
namespace WES;

defined( 'ABSPATH' ) || exit;

final class Search_Replace {
	private string $input;
	private int $offset = 0;
	private array $map;

	public static function value( string $value, array $map ): string {
		if ( strlen( $value ) > Database::MAX_CELL ) {
			throw new \RuntimeException( 'A database value exceeds the supported bounded row size.' );
		}
		$parser        = new self();
		$parser->input = $value;
		$parser->map   = $map;
		if ( preg_match( '/^(?:[abisOdRCrE]:|N;)/', $value ) ) {
			$result = $parser->token( 0 );
			if ( $parser->offset !== strlen( $value ) ) {
				throw new \RuntimeException( 'Trailing data in a serialized database value.' );
			}
			return $result;
		}
		return $parser->text( $value );
	}

	private function text( string $value ): string {
		$map = $this->map;
		foreach ( $this->map as $from => $to ) {
			$map[ str_replace( '/', '\\/', $from ) ] = str_replace( '/', '\\/', $to );
			$map[ str_replace( '/', '\\u002f', $from ) ] = str_replace( '/', '\\u002f', $to );
		}
		return strtr( $value, $map );
	}

	private function take( string $expected ): void {
		if ( substr( $this->input, $this->offset, strlen( $expected ) ) !== $expected ) {
			throw new \RuntimeException( 'Malformed PHP serialization. Import stopped without applying data.' );
		}
		$this->offset += strlen( $expected );
	}

	private function number(): int {
		if ( ! preg_match( '/\G([0-9]{1,9}):/A', $this->input, $match, 0, $this->offset ) ) {
			throw new \RuntimeException( 'Invalid serialized length.' );
		}
		$this->offset += strlen( $match[0] );
		return (int) $match[1];
	}

	private function quoted( int $length ): string {
		$this->take( '"' );
		$value         = substr( $this->input, $this->offset, $length );
		$this->offset += $length;
		$this->take( '"' );
		return $value;
	}

	private function token( int $depth ): string {
		if ( $depth > 64 || $this->offset >= strlen( $this->input ) ) {
			throw new \RuntimeException( 'Serialized data is truncated or nested too deeply.' );
		}
		$type = $this->input[ $this->offset ];
		if ( 'N' === $type ) {
			$this->take( 'N;' );
			return 'N;';
		}
		if ( in_array( $type, array( 'b', 'i', 'd', 'R', 'r' ), true ) ) {
			if ( ! preg_match( '/\G(?:b:[01]|i:-?[0-9]+|d:(?:-?(?:[0-9]+(?:\.[0-9]*)?(?:E[+-]?[0-9]+)?|INF)|NAN)|[Rr]:[1-9][0-9]*);/Ai', $this->input, $match, 0, $this->offset ) ) {
				throw new \RuntimeException( 'Invalid serialized scalar or reference.' );
			}
			$this->offset += strlen( $match[0] );
			return $match[0];
		}
		$this->take( $type . ':' );
		if ( 's' === $type || 'E' === $type ) {
			$value = $this->quoted( $this->number() );
			$this->take( ';' );
			// A nested serialized string is common in page-builder metadata.
			$value = 's' === $type ? self::nested( $value, $this->map, $depth ) : $value;
			return $type . ':' . strlen( $value ) . ':"' . $value . '";';
		}
		if ( 'C' === $type ) {
			throw new \RuntimeException( 'Custom Serializable payloads are unsupported and require an explicit migration adapter.' );
		}
		if ( 'a' !== $type && 'O' !== $type ) {
			throw new \RuntimeException( 'Unsupported serialized type.' );
		}
		$prefix = $type . ':';
		if ( 'O' === $type ) {
			$class   = $this->quoted( $this->number() );
			$prefix .= strlen( $class ) . ':"' . $class . '":';
			$this->take( ':' );
		}
		$count = $this->number();
		if ( $count > 100000 ) {
			throw new \RuntimeException( 'Serialized collection exceeds the bounded parser limit.' );
		}
		$this->take( '{' );
		$result = $prefix . $count . ':{';
		for ( $index = 0; $index < $count; ++$index ) {
			$result .= $this->token( $depth + 1 ) . $this->token( $depth + 1 );
		}
		$this->take( '}' );
		return $result . '}';
	}

	private static function nested( string $value, array $map, int $depth ): string {
		$parser = new self();
		$parser->input = $value;
		$parser->map = $map;
		if ( preg_match( '/^(?:a|O|s):[0-9]+:/', $value ) ) {
			$result = $parser->token( $depth + 1 );
			if ( $parser->offset !== strlen( $value ) ) {
				throw new \RuntimeException( 'Malformed nested serialization.' );
			}
			return $result;
		}
		return $parser->text( $value );
	}

	public static function prefix_key( string $value, string $source, string $destination ): string {
		return str_starts_with( $value, $source ) ? $destination . substr( $value, strlen( $source ) ) : $value;
	}
}
