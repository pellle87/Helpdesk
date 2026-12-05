<?php
/**
 * SP-metadata för import hos identitetsleverantören.
 */
require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/samlmetadata+xml; charset=utf-8');
header('Content-Disposition: inline; filename="helpdesk-sp-metadata.xml"');

echo Saml::metadataXml();
