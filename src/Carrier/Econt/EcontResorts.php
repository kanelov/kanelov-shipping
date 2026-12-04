<?php
namespace Kanelov\Shipping\Carrier\Econt;

/**
 * Курорти, които Еконт не води като населено място, а като улица или квартал на друг град
 * (напр. „к.к.Пампорово“ е улица на Смолян). Клиентът ги търси като населено място, затова търсенето
 * на градове ги предлага („Пампорово (к.к., Смолян)“) и при избор попълва града и улицата/квартала.
 *
 * Данните са от номенклатурите на Еконт (getStreets/getQuarters за всички населени места, 04.12.2026).
 * Курортите, които Еконт води като отделно населено място (Слънчев бряг, Златни пясъци, Свети Константин
 * и Елена, Боровец, Банско, Елените, Свети Влас, Китен, Паничище, Обзор…), не са тук: те се намират директно.
 * Без WordPress зависимости, за да е тестваемо.
 */
final class EcontResorts {

	/** name: как го пише клиентът; city_id/city: населеното място в Еконт; street или quarter: точното име в Еконт. */
	const LIST = [
		[ 'name' => 'Пампорово', 'kind' => 'к.к.', 'aliases' => [ 'pamporovo' ], 'city_id' => 76, 'city' => 'Смолян', 'street' => 'к.к.Пампорово' ],
		[ 'name' => 'Семково', 'kind' => 'к.к.', 'aliases' => [ 'semkovo' ], 'city_id' => 1277, 'city' => 'Белица', 'street' => 'К.К. Семково' ],
		[ 'name' => 'Слънчев ден', 'kind' => 'к.к.', 'aliases' => [ 'slanchev den', 'sunny day' ], 'city_id' => 37, 'city' => 'Свети Константин И Елена', 'street' => 'к.к. Слънчев ден' ],
		[ 'name' => 'Клиф Бийч', 'kind' => 'к.к.', 'aliases' => [ 'клиф', 'cliff beach' ], 'city_id' => 1301, 'city' => 'Обзор', 'street' => 'к.к Клиф' ],
		[ 'name' => 'Аркутино', 'kind' => 'к-кс', 'aliases' => [ 'arkutino' ], 'city_id' => 124, 'city' => 'Приморско', 'quarter' => 'к-кс Аркутино' ],
		[ 'name' => 'Нестинарка', 'kind' => 'къмпинг', 'aliases' => [ 'nestinarka' ], 'city_id' => 119, 'city' => 'Царево', 'quarter' => 'Нестинарка' ],
		[ 'name' => 'Сарафово', 'kind' => 'кв.', 'aliases' => [ 'sarafovo' ], 'city_id' => 2, 'city' => 'Бургас', 'quarter' => 'кв. Сарафово' ],
		[ 'name' => 'Крапец', 'kind' => 'с.', 'aliases' => [ 'krapets', 'krapec' ], 'city_id' => 1290, 'city' => 'Шабла', 'quarter' => 'Крапец' ],
		[ 'name' => 'Кошарица', 'kind' => 'с.', 'aliases' => [ 'kosharitsa', 'kosharica' ], 'city_id' => 122, 'city' => 'Слънчев бряг', 'street' => 'Вилна зона с.Кошарица' ],
	];

	/** Дали улицата е курорт от списъка (там клиентът често не знае номер, а пише името на хотела). */
	public static function is_resort_street( string $street ): bool {
		$street = mb_strtolower( trim( $street ) );
		foreach ( self::LIST as $resort ) {
			if ( isset( $resort['street'] ) && mb_strtolower( $resort['street'] ) === $street ) {
				return true;
			}
		}
		return false;
	}

	/** Малки букви, без „к.к.“, „кк“, „к-кс“, „кв.“, „с.“, „курортен комплекс“ отпред и без излишни интервали. */
	public static function normalize( string $q ): string {
		$q = mb_strtolower( trim( $q ) );
		$q = preg_replace( '/^(курортен\s+комплекс|к\.?\s*к\.?|к-кс|кв\.|с\.|село)\s*/u', '', $q ) ?? $q;
		return trim( preg_replace( '/\s+/u', ' ', $q ) ?? $q );
	}

	/**
	 * Курортите, чието име или друго изписване започва с търсения текст (поне 3 знака).
	 *
	 * @return array<int, array{name: string, kind: string, city_id: int, city: string, street?: string, quarter?: string}>
	 */
	public static function search( string $q ): array {
		$q = self::normalize( $q );
		if ( mb_strlen( $q ) < 3 ) {
			return [];
		}
		$out = [];
		foreach ( self::LIST as $resort ) {
			foreach ( array_merge( [ $resort['name'] ], $resort['aliases'] ) as $name ) {
				if ( str_starts_with( self::normalize( $name ), $q ) ) {
					$out[] = $resort;
					break;
				}
			}
		}
		return $out;
	}
}
