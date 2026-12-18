# Upgrade Information

Following steps are necessary during updating to newer versions.

## Upgrade to 1.3.8
- [PQL] Relation filters (`<relation>:<entity>.<field> ...`) are evaluated for the user of the search: they need the
  permission for the type of the related elements and match elements in the workspaces of the user only, like the
  main query of the search does. `ProcessorInterface::process()` takes the user as an optional third argument. The
  search services pass the user of the search, so there is nothing to change for them. If you call `process()`
  yourself for a user, pass the user; without a user the relation filters are not limited.
- [PQL] The value of a relation filter is quoted correctly when the sub query is built, so quotes inside of the
  value stay part of the value.
- [Internal] `SubQueriesProcessor` takes a `UserPermissionServiceInterface` and a workspace `QueryServiceInterface`
  as additional constructor arguments, and `PqlAdapterInterface::processSubQueries()` and
  `SubQueriesProcessorInterface::processSubQueries()` take the user as an additional argument.

## Upgrade to 1.3.0
- [Indexing] Added support for Elasticsearch in parallel to Opensearch. Opensearch remains the default search technology. If you are using Elasticsearch, you need to update your symfony configuration as follows:
```yml 
pimcore_generic_data_index:
  index_service:
    client_params:
      client_name: default
      client_type: 'elasticsearch'
```
- [Indexing] Introduced new service alias `generic-data-index.search-client`. This will replace deprecated alias `generic-data-index.opensearch-client` which will be removed in the next major version. 
The new service alias can be used to inject the search client into your services. This search client is an instance of `Pimcore\SearchClient\SearchClientInterface` which is a common interface for OpenSearch and Elasticsearch clients.
- Classes under OpenSearch namespaces are now deprecated and will be removed in the next major version. Please use the classes under the DefaultSearch namespace instead.
- Execute the following command to reindex all elements to be able to use all new features or when switching between OpenSearch and Elasticsearch:

  ```bin/console generic-data-index:update:index```

## Upgrade to 1.1.0
- Execute the following command to reindex all elements to be able to use all new features:

  ```bin/console generic-data-index:update:index```
