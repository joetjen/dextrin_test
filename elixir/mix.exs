defmodule DextrinTest.MixProject do
  use Mix.Project

  def project do
    [
      app: :dextrin_test_elixir,
      version: "0.1.0",
      elixir: "~> 1.19",
      deps: deps()
    ]
  end

  def application, do: [extra_applications: [:logger]]

  # Path dependency on the sibling checkout -- this project is never
  # published, it always exercises whatever's currently on disk.
  defp deps do
    [{:dextrin, path: "../../dextrin"}]
  end
end
