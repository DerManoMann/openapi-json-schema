<?php declare(strict_types=1);

namespace Radebatz\OpenApi\JsonSchema;

use Composer\InstalledVersions;
use OpenApi\Assembler;
use OpenApi\Augmenter\Inheritance;
use OpenApi\Contracts\KeyResolverInterface;
use OpenApi\Resolver\Concerns\KeyResolverTrait;
use OpenApi\Spec\AbstractAttribute;
use OpenApi\Spec as OA;
use OpenApi\Specification\ComponentKey;
use OpenApi\Specification\ComponentName;
use OpenApi\Type\TypeResolver;
use OpenApi\Type\TypeStringsTrait;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Radebatz\TypeInfoExtras\Type\ExplicitType;
use Radebatz\TypeInfoExtras\TypeMapper;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\Dialect;
use Symfony\Component\JsonSchema\Direction;
use Symfony\Component\JsonSchema\Exception\ExceptionInterface;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\JsonSchema\SchemaGenerator;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\ObjectType;

/**
 * Describes a referenced class that has no OpenAPI attributes with the schema symfony/json-schema generates for it.
 *
 * `JsonSchemaPlugin` adds it. Added by hand, it goes after swagger-php's own resolver, so a class with attributes is still described by them:
 *
 * ```php
 * (new Builder())->withResolver(fn (Resolver $resolver) => $resolver->withResolvers(
 *     fn (TypedList $resolvers) => $resolvers->add(new JsonSchemaResolver()),
 * ));
 * ```
 *
 * Only the class asked for becomes a component. A class it references is referenced by name
 * and resolved like any other, so it is described by its attributes if it has them, and by
 * this resolver otherwise. swagger-php names the components; the names Symfony picks are dropped.
 *
 * A key's `groups` and `direction` qualifiers describe the class with those settings instead
 * of the constructor's, and the classes it references keep the qualifiers, apart from one with
 * OpenAPI attributes, which is referenced plain and described by them:
 *
 * ```php
 * new OA\Schema\Ref(ref: Author::class, qualifiers: ['groups' => ['summary'], 'direction' => 'output'])
 * ```
 *
 * A key with any other qualifier is left to the next resolver.
 *
 * A generic class is described once, whatever its type arguments, unless `$typeArguments` is on.
 * Then a key with type arguments, such as `Envelope<Customer>`, is described as that type, and a
 * class it references with type arguments is given them as a type expression, so swagger-php asks
 * for that key in turn. A class with OpenAPI attributes, or with no template for each type
 * argument, is left to swagger-php's `Generics`. Binding a class's templates to its type arguments
 * takes symfony/type-info 8.2; with an older version a generic class is described once, with a warning.
 */
class JsonSchemaResolver implements KeyResolverInterface, LoggerAwareInterface
{
    use KeyResolverTrait;
    use LoggerAwareTrait;
    use TypeStringsTrait;

    protected SchemaGenerator $generator;

    protected SchemaFactory $factory;

    protected ?TypeResolver $typeResolver = null;

    /**
     * @param Direction|null        $direction                describe a class as input or output only; with none, one schema describes both through `readOnly` and `writeOnly`
     * @param list<string>          $groups                   the serializer groups every class is described with; with none, every property is described
     * @param bool                  $qualifyAttributedClasses keep the qualifiers on a reference to a class with OpenAPI attributes too, so it is described by this resolver instead of its attributes
     * @param bool|\Closure(): bool $typeArguments            describe a generic class once per set of type arguments; a closure is asked once, when a generic class first comes up
     */
    public function __construct(
        protected ?Direction $direction = null,
        protected array $groups = [],
        protected bool $qualifyAttributedClasses = false,
        protected bool|\Closure $typeArguments = false,
    ) {
        $this->generator = SchemaGenerator::create();
        $this->factory = new SchemaFactory();
    }

    public function resolveKey(ComponentKey $key, Assembler $assembler): bool
    {
        $fqcn = $key->class;

        // PHP's own classes, like DateTimeImmutable, are described inline where they are used, never as a component
        if ((!class_exists($fqcn) && !enum_exists($fqcn)) || (new \ReflectionClass($fqcn))->isInternal()) {
            return false;
        }

        $configuration = $this->configuration($key);
        if ($configuration === null) {
            return false;
        }
        [$direction, $groups] = $configuration;

        $type = enum_exists($fqcn) ? Type::enum($fqcn) : Type::object($fqcn);
        if ($key->typeArguments !== []) {
            if (!$this->describesTypeArguments()
                // swagger-php's `Generics` describes these, or reports why it does not
                || count($this->typeResolver()->templatesOf($fqcn)) !== count($key->typeArguments)
                || (($key->qualifiers === [] || !$this->qualifyAttributedClasses) && $this->hasAttributes($fqcn, $assembler))
            ) {
                return false;
            }

            $type = Type::generic($type, ...self::typesOf($key->typeArguments));
        }

        $dialect = Dialect::openApi31();
        $document = new SchemaDocument();

        try {
            $schema = $this->generator->generate(
                $type,
                new Configuration(dialect: $dialect, groups: $groups, direction: $direction),
                $document,
            );
        } catch (ExceptionInterface) {
            return false;
        }

        $classes = $document->getDefinitionClasses();
        $types = $document->getDefinitionTypes();
        $definitions = $schema->getDefinitions();
        $root = (array) $schema->getRoot();

        // the class asked for is usually a definition itself, with a root that only references it
        if (is_string($root['$ref'] ?? null) && count($root) === 1) {
            $root = (array) ($definitions[substr($root['$ref'], strlen($dialect->refPath))] ?? $root);
        }

        $component = $this->factory->create($root, function (string $ref) use ($dialect, $classes, $types, $key, $assembler): string|OA\Schema {
            $name = str_starts_with($ref, $dialect->refPath) ? substr($ref, strlen($dialect->refPath)) : null;
            if (!isset($classes[$name])) {
                return $ref;
            }

            $type = $types[$name];
            $class = $classes[$name];
            $qualifiers = $key->qualifiers === [] || (!$this->qualifyAttributedClasses && $this->hasAttributes($class, $assembler))
                ? []
                : $key->qualifiers;

            if ($type instanceof GenericType && $this->describesTypeArguments()) {
                return (new OA\Schema())->setTypeExpression($this->typeExpression($type), $qualifiers);
            }

            return $qualifiers === [] ? $class : new OA\Schema\Ref(ref: $class, qualifiers: $qualifiers);
        });

        $component->setReflector(new \ReflectionClass($fqcn));

        // Symfony already put the inherited properties in, so swagger-php must not add the parent again
        $component->setMeta(Inheritance\Schemas::class, false);
        // so a later look for the class's attributes does not take this component for them
        $component->setMeta(self::class, true);

        if (!$key->isPlain()) {
            $component->setComponentKey($key);
        }

        $assembler->getSpecification()->add($component);

        return true;
    }

    /**
     * The direction and groups a key asks for, each falling back to the constructor's, or null for a key this resolver does not know.
     *
     * @return array{Direction|null, list<string>}|null
     */
    protected function configuration(ComponentKey $key): ?array
    {
        $direction = $this->direction;
        $groups = $this->groups;

        foreach ($key->qualifiers as $name => $value) {
            if ($name === 'groups') {
                $groups = array_map(strval(...), (array) $value);
            } elseif ($name === 'direction') {
                $direction = match ($value) {
                    'input' => Direction::Input,
                    'output' => Direction::Output,
                    default => null,
                };
                if ($direction === null) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return [$direction, $groups];
    }

    /**
     * Whether a generic class is described once per set of type arguments, asking the closure given for it once.
     *
     * Never with a symfony/type-info that cannot bind templates, which is reported once.
     */
    protected function describesTypeArguments(): bool
    {
        if ($this->typeArguments instanceof \Closure) {
            $this->typeArguments = (bool) ($this->typeArguments)();
        }

        if ($this->typeArguments) {
            $version = InstalledVersions::getVersion('symfony/type-info');
            if ($version !== null && version_compare($version, '8.2.0.0-dev', '<')) {
                $this->typeArguments = false;
                $this->logger?->warning('symfony/type-info {version} does not bind templates to type arguments, so each generic class is described once', [
                    'version' => InstalledVersions::getPrettyVersion('symfony/type-info'),
                    'hint' => 'update symfony/type-info to 8.2 or later',
                ]);
            }
        }

        return $this->typeArguments;
    }

    protected function typeResolver(): TypeResolver
    {
        return $this->typeResolver ??= new TypeResolver();
    }

    /**
     * A type written as a type expression, each class name fully qualified, so it means the same type wherever the schema sits.
     *
     * A type only the docblock resolver knows is written as the builtin it narrows, as in a key.
     *
     * @param GenericType<*> $type
     */
    protected function typeExpression(GenericType $type): string
    {
        // the class name stays as it is, only its written form gets the leading backslash
        $qualified = static fn (ObjectType $objectType): ObjectType => new class ($objectType->getClassName()) extends ObjectType {
            public function __toString(): string
            {
                return '\\' . ltrim(parent::__toString(), '\\');
            }
        };

        return (string) TypeMapper::map($type, static fn (Type $part): Type => match (true) {
            $part instanceof ExplicitType => $part->getBuiltinType(),
            $part instanceof ObjectType => $qualified($part),
            default => $part,
        });
    }

    /**
     * Whether the class is described by its OpenAPI attributes, as swagger-php's own resolver decides it: collected, the specification has a component for it.
     *
     * A component this resolver added does not count, and says the class has none: it was described here because it had none.
     *
     * @param class-string $fqcn
     */
    protected function hasAttributes(string $fqcn, Assembler $assembler): bool
    {
        $key = new ComponentKey($fqcn);
        $components = $this->componentsOf($key, $assembler);
        if ($components === []) {
            $assembler->collect(new \ReflectionClass($fqcn));
            $components = $this->componentsOf($key, $assembler);
        }

        return array_filter($components, static fn (object $component): bool => !$component instanceof AbstractAttribute || $component->getMeta(self::class) !== true) !== [];
    }

    /**
     * The components the specification files under the key, in every bucket.
     *
     * @return list<object>
     */
    protected function componentsOf(ComponentKey $key, Assembler $assembler): array
    {
        $index = $assembler->getSpecification()->buildComponentIndex();

        return array_merge(...array_map(static fn (string $bucket): array => array_values($index->findAllByKey($key, $bucket)), ComponentName::BUCKETS));
    }
}
