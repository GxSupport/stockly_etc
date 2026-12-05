import { queryParams, type RouteQueryOptions, type RouteDefinition, type RouteFormDefinition, applyUrlDefaults } from './../../wayfinder'
/**
* @see \App\Http\Controllers\WarehouseTypeController::index
* @see app/Http/Controllers/WarehouseTypeController.php:17
* @route '/warehouse-types'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/warehouse-types',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\WarehouseTypeController::index
* @see app/Http/Controllers/WarehouseTypeController.php:17
* @route '/warehouse-types'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\WarehouseTypeController::index
* @see app/Http/Controllers/WarehouseTypeController.php:17
* @route '/warehouse-types'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::index
* @see app/Http/Controllers/WarehouseTypeController.php:17
* @route '/warehouse-types'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::index
* @see app/Http/Controllers/WarehouseTypeController.php:17
* @route '/warehouse-types'
*/
const indexForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::index
* @see app/Http/Controllers/WarehouseTypeController.php:17
* @route '/warehouse-types'
*/
indexForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::index
* @see app/Http/Controllers/WarehouseTypeController.php:17
* @route '/warehouse-types'
*/
indexForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: index.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

index.form = indexForm

/**
* @see \App\Http\Controllers\WarehouseTypeController::create
* @see app/Http/Controllers/WarehouseTypeController.php:34
* @route '/warehouse-types/create'
*/
export const create = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: create.url(options),
    method: 'get',
})

create.definition = {
    methods: ["get","head"],
    url: '/warehouse-types/create',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\WarehouseTypeController::create
* @see app/Http/Controllers/WarehouseTypeController.php:34
* @route '/warehouse-types/create'
*/
create.url = (options?: RouteQueryOptions) => {
    return create.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\WarehouseTypeController::create
* @see app/Http/Controllers/WarehouseTypeController.php:34
* @route '/warehouse-types/create'
*/
create.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: create.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::create
* @see app/Http/Controllers/WarehouseTypeController.php:34
* @route '/warehouse-types/create'
*/
create.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: create.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::create
* @see app/Http/Controllers/WarehouseTypeController.php:34
* @route '/warehouse-types/create'
*/
const createForm = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: create.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::create
* @see app/Http/Controllers/WarehouseTypeController.php:34
* @route '/warehouse-types/create'
*/
createForm.get = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: create.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::create
* @see app/Http/Controllers/WarehouseTypeController.php:34
* @route '/warehouse-types/create'
*/
createForm.head = (options?: RouteQueryOptions): RouteFormDefinition<'get'> => ({
    action: create.url({
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'HEAD',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'get',
})

create.form = createForm

/**
* @see \App\Http\Controllers\WarehouseTypeController::store
* @see app/Http/Controllers/WarehouseTypeController.php:39
* @route '/warehouse-types/create'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/warehouse-types/create',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\WarehouseTypeController::store
* @see app/Http/Controllers/WarehouseTypeController.php:39
* @route '/warehouse-types/create'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\WarehouseTypeController::store
* @see app/Http/Controllers/WarehouseTypeController.php:39
* @route '/warehouse-types/create'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::store
* @see app/Http/Controllers/WarehouseTypeController.php:39
* @route '/warehouse-types/create'
*/
const storeForm = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::store
* @see app/Http/Controllers/WarehouseTypeController.php:39
* @route '/warehouse-types/create'
*/
storeForm.post = (options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: store.url(options),
    method: 'post',
})

store.form = storeForm

/**
* @see \App\Http\Controllers\WarehouseTypeController::setActive
* @see app/Http/Controllers/WarehouseTypeController.php:48
* @route '/warehouse-types/{warehouseType}/active'
*/
export const setActive = (args: { warehouseType: number | { id: number } } | [warehouseType: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: setActive.url(args, options),
    method: 'patch',
})

setActive.definition = {
    methods: ["patch"],
    url: '/warehouse-types/{warehouseType}/active',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\WarehouseTypeController::setActive
* @see app/Http/Controllers/WarehouseTypeController.php:48
* @route '/warehouse-types/{warehouseType}/active'
*/
setActive.url = (args: { warehouseType: number | { id: number } } | [warehouseType: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { warehouseType: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'id' in args) {
        args = { warehouseType: args.id }
    }

    if (Array.isArray(args)) {
        args = {
            warehouseType: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        warehouseType: typeof args.warehouseType === 'object'
        ? args.warehouseType.id
        : args.warehouseType,
    }

    return setActive.definition.url
            .replace('{warehouseType}', parsedArgs.warehouseType.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\WarehouseTypeController::setActive
* @see app/Http/Controllers/WarehouseTypeController.php:48
* @route '/warehouse-types/{warehouseType}/active'
*/
setActive.patch = (args: { warehouseType: number | { id: number } } | [warehouseType: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: setActive.url(args, options),
    method: 'patch',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::setActive
* @see app/Http/Controllers/WarehouseTypeController.php:48
* @route '/warehouse-types/{warehouseType}/active'
*/
const setActiveForm = (args: { warehouseType: number | { id: number } } | [warehouseType: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: setActive.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'PATCH',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

/**
* @see \App\Http\Controllers\WarehouseTypeController::setActive
* @see app/Http/Controllers/WarehouseTypeController.php:48
* @route '/warehouse-types/{warehouseType}/active'
*/
setActiveForm.patch = (args: { warehouseType: number | { id: number } } | [warehouseType: number | { id: number } ] | number | { id: number }, options?: RouteQueryOptions): RouteFormDefinition<'post'> => ({
    action: setActive.url(args, {
        [options?.mergeQuery ? 'mergeQuery' : 'query']: {
            _method: 'PATCH',
            ...(options?.query ?? options?.mergeQuery ?? {}),
        }
    }),
    method: 'post',
})

setActive.form = setActiveForm

const warehouseTypes = {
    index: Object.assign(index, index),
    create: Object.assign(create, create),
    store: Object.assign(store, store),
    setActive: Object.assign(setActive, setActive),
}

export default warehouseTypes