<?php
/** Export the installed field contract for the portable content compiler. */
define( 'ABSPATH', __DIR__ );
function __( $text, $domain = '' ) { return $text; }
require __DIR__ . '/../plugins/greendawn-core/includes/Modules/Module_Interface.php';
require __DIR__ . '/../plugins/greendawn-core/includes/Modules/Guides.php';
require __DIR__ . '/../plugins/greendawn-core/includes/Modules/Guide_Fields.php';
use Greendawn_Core\Modules\Guide_Fields;
echo json_encode( array( 'version' => Guide_Fields::VERSION, 'prefixes' => Guide_Fields::PREFIXES, 'fields' => array_combine( array_keys( Guide_Fields::PREFIXES ), array_map( array( Guide_Fields::class, 'fields' ), array_keys( Guide_Fields::PREFIXES ) ) ) ), JSON_THROW_ON_ERROR );
