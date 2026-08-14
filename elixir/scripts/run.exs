# One role-driven runner shared by every step this language might be
# asked to play in the cross-language round trip (see ../../README.md
# for the full pipeline). Invoked as:
#
#   mix run scripts/run.exs -- <role> --schema PATH [--original PATH]
#     [--in-dxn PATH] [--in-dxnb PATH] [--out-dxn PATH] [--out-dxnb PATH]
#     [--final-dxn PATH]
#
# role = start | relay | finish -- see README.md for exactly what each
# one reads/writes/compares.

defmodule Widget do
  @moduledoc """
  The one schema-backed struct `data/schema.dxns` declares (`Widget`),
  materialized to a real Elixir struct here rather than left as the
  generic field map every language falls back to without a registered
  materializer -- see `data/schema.dxns`'s own comment for why every
  language runner registers the equivalent pair (struct module +
  materializer) for its own native struct/class.
  """
  defstruct [:id, :label, :tags, :rating, :note]
end

defmodule Runner do
  def read!(path), do: File.read!(path)

  def write!(path, content) do
    File.write!(path, content)
  end

  def compile_schema!(schema_path) do
    case Dextrin.decode(read!(schema_path)) do
      {:ok, doc} ->
        case Dextrin.Schema.compile(doc, Dextrin.Registry.new()) do
          {:ok, registry} -> register_widget(registry)
          {:error, err} -> fail("failed to compile schema #{schema_path}: #{inspect(err)}")
        end

      {:error, err} ->
        fail("failed to decode schema #{schema_path}: #{inspect(err)}")
    end
  end

  defp register_widget(registry) do
    registry
    |> Dextrin.Registry.put_struct_module("Widget", Widget)
    |> Dextrin.Registry.put_struct_materializer("Widget", fn %{
                                                                id: id,
                                                                label: label,
                                                                tags: tags,
                                                                rating: rating,
                                                                note: note
                                                              } ->
      {:ok, %Widget{id: id, label: label, tags: tags, rating: rating, note: note}}
    end)
  end

  def decode_text!(path, registry) do
    case Dextrin.decode(read!(path), registry: registry) do
      {:ok, value} -> value
      {:error, err} -> fail("decode failed for #{path}: #{inspect(err)}")
    end
  end

  def decode_binary!(path, registry) do
    case Dextrin.decode_binary(read!(path), registry: registry) do
      {:ok, value} -> value
      {:error, err} -> fail("decode_binary failed for #{path}: #{inspect(err)}")
    end
  end

  def encode_text!(value, registry) do
    case Dextrin.encode(value, registry: registry, pretty: true) do
      {:ok, text} -> text
      {:error, err} -> fail("encode failed: #{inspect(err)}")
    end
  end

  def encode_binary!(value, registry) do
    case Dextrin.encode_binary(value, registry: registry) do
      {:ok, bytes} -> bytes
      {:error, err} -> fail("encode_binary failed: #{inspect(err)}")
    end
  end

  def pretty_print(label, value) do
    IO.puts("=== internal representation (#{label}) [elixir/dextrin] ===")
    IO.inspect(value, pretty: true, limit: :infinity, printable_limit: :infinity)
  end

  def assert_equal!(a, b, context) do
    if normalize(a) != normalize(b) do
      IO.puts(:stderr, "MISMATCH (#{context}): decoded .dxn and .dxnb values differ")
      IO.inspect(a, label: "dxn ", pretty: true, limit: :infinity)
      IO.inspect(b, label: "dxnb", pretty: true, limit: :infinity)
      fail("structural equality check failed (#{context})")
    end
  end

  # Plain `==`/`!=` is sufficient for every DXN value *except* `Regex`
  # (`dextrin`'s own round-trip property test excludes it for the same
  # reason, see its moduledoc): `Regex.compile/2` embeds a fresh,
  # per-call `re_pattern` NIF reference, so two structurally-identical
  # regexes decoded via two independent calls are never `==` -- an
  # implementation-detail non-determinism, not an actual decode
  # mismatch. Reduce every `%Regex{}` to its logical identity (source +
  # flags) before comparing; every other value passes through
  # unchanged, recursing only as far as needed to find a nested Regex.
  defp normalize(%Regex{source: source, opts: opts}), do: {:__regex__, source, Enum.sort(opts)}
  defp normalize(%MapSet{} = set), do: set |> Enum.map(&normalize/1) |> MapSet.new()
  defp normalize(%_{} = struct), do: struct
  defp normalize(map) when is_map(map), do: Map.new(map, fn {k, v} -> {normalize(k), normalize(v)} end)
  defp normalize(list) when is_list(list), do: Enum.map(list, &normalize/1)
  defp normalize(tuple) when is_tuple(tuple), do: tuple |> Tuple.to_list() |> Enum.map(&normalize/1) |> List.to_tuple()
  defp normalize(other), do: other

  def fail(message) do
    IO.puts(:stderr, message)
    System.halt(1)
  end
end

[role | rest] =
  case System.argv() do
    ["--" | args] -> args
    args -> args
  end

{opts, _positional, invalid} =
  OptionParser.parse(rest,
    strict: [
      schema: :string,
      original: :string,
      in_dxn: :string,
      in_dxnb: :string,
      out_dxn: :string,
      out_dxnb: :string,
      final_dxn: :string
    ]
  )

if invalid != [] do
  Runner.fail("unrecognized options: #{inspect(invalid)}")
end

registry = Runner.compile_schema!(opts[:schema])

case role do
  "start" ->
    value = Runner.decode_text!(opts[:original], registry)
    Runner.pretty_print("start", value)
    Runner.write!(opts[:out_dxn], Runner.encode_text!(value, registry))
    Runner.write!(opts[:out_dxnb], Runner.encode_binary!(value, registry))

  "relay" ->
    v1 = Runner.decode_text!(opts[:in_dxn], registry)
    v2 = Runner.decode_binary!(opts[:in_dxnb], registry)
    Runner.assert_equal!(v1, v2, "relay")
    Runner.pretty_print("relay", v1)
    Runner.write!(opts[:out_dxn], Runner.encode_text!(v1, registry))
    Runner.write!(opts[:out_dxnb], Runner.encode_binary!(v1, registry))

  "finish" ->
    v1 = Runner.decode_text!(opts[:in_dxn], registry)
    v2 = Runner.decode_binary!(opts[:in_dxnb], registry)
    Runner.assert_equal!(v1, v2, "finish")
    Runner.pretty_print("finish", v1)

    final_text = Runner.encode_text!(v1, registry)
    Runner.write!(opts[:final_dxn], final_text)

    original_value = Runner.decode_text!(opts[:original], registry)
    final_value = Runner.decode_text!(opts[:final_dxn], registry)
    Runner.assert_equal!(original_value, final_value, "finish (original vs. final)")

    IO.puts("ROUND TRIP OK (elixir/dextrin, finish)")

  other ->
    Runner.fail("unknown role: #{other}")
end
