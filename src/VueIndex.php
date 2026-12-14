<?php

namespace Csgt\Crud;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\View\View;

final class VueIndex
{
    public const MEDIA_TYPE = 'application/vnd.csgt.crud-index+json';

    public static function schema(Request $request, View $index)
    {
        $definition = $index->getData();

        $baseUrl = rtrim(url($request->path()), '/');
        $query = $request->getQueryString();
        $querySuffix = $query ? '?'.$query : '';
        $columns = $definition['filterColumns'];

        foreach ($definition['columns'] as $index => $field) {
            $columns[$index] += Arr::only($field, ['class', 'decimals', 'utc', 'filepath', 'filewidth', 'target']);
        }

        $order = [];
        foreach ($definition['orders'] as $column => $direction) {
            $order[] = ['column' => $column, 'dir' => $direction];
        }

        return response()->json([
            'title' => $definition['title'],
            'columns' => $columns,
            'showSearch' => $definition['showSearch'],
            'stateSave' => $definition['stateSave'],
            'responsive' => $definition['responsive'],
            'perPage' => (int) $definition['perPage'],
            'order' => $order,
            'dataUrl' => $baseUrl.'/data'.$querySuffix,
            'createUrl' => empty($definition['permisos']['create']) ? null : $baseUrl.'/create'.$querySuffix,
            'editUrl' => empty($definition['permisos']['update']) ? null : $baseUrl.'/{id}/edit'.$querySuffix,
            'deleteUrl' => empty($definition['permisos']['destroy']) ? null : $baseUrl.'/{id}'.$querySuffix,
            'extraActions' => $definition['extraActions'],
            'extraButtons' => $definition['extraButtons'],
            'queryString' => $query,
            'locale' => str_replace('_', '-', app()->getLocale()),
            'labels' => self::labels(),
        ], 200, [
            'Content-Type' => self::MEDIA_TYPE,
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Accept',
        ]);
    }

    private static function labels()
    {
        $shared = [
            'agregar', 'editar', 'ver', 'eliminar', 'seguro', 'agregarfiltro', 'quitarfiltro',
            'sProcessing', 'sZeroRecords', 'sFirst', 'sPrevious', 'sNext', 'sLast',
        ];

        return array_merge(
            Arr::only(trans('csgtcrud::crud', [], 'en'), $shared),
            Arr::only((array) trans('csgtcrud::crud'), $shared),
            trans('csgtcrud::vue', [], 'en'),
            (array) trans('csgtcrud::vue')
        );
    }
}
