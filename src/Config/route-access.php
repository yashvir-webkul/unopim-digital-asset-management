<?php

$assetReaders = ['dam.asset.view', 'dam.asset_assign'];

return [
    'admin.dam.action_request.status'                    => ['dam'],
    'admin.dam.directory.assets'                         => ['dam.asset.view'],
    'admin.dam.explorer.mass_copy'                       => ['dam.asset.upload', 'dam.directory.store'],
    'admin.dam.explorer.mass_move'                       => ['dam.asset.moved', 'dam.directory.moved'],
    'admin.dam.file.thumbnail'                           => $assetReaders,
    'admin.dam.file.preview'                             => $assetReaders,
    'admin.dam.file.cover-art'                           => $assetReaders,
    'admin.dam.shared-links.active_for_target'           => ['dam.asset.share', 'dam.directory.share'],
    'admin.dam.tags.list'                                => ['dam.tags', 'dam.asset.view', 'dam.asset.update'],
    'admin.dam.data_transfer.export_filters.directories' => ['data_transfer.export'],
    'admin.dam.data_transfer.export_filters.tags'        => ['data_transfer.export'],
    'admin.dam.data_transfer.export_filters.file_types'  => ['data_transfer.export'],
];
