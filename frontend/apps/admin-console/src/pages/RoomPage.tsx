import { useState } from "react";
import { request } from "@gym-platform/api-client";
import { Modal } from "@gym-platform/design-system";
import {
  useResource,
  useAction,
  ActionFeedback,
  Feedback,
  BikePlan,
  type Layout,
  type Bike,
} from "../management";
export function RoomPage() {
  const resource = useResource<Layout[]>("/spinning/layouts");
  if (!resource.data)
    return (
      <>
        <h1>Salle de Spinning</h1>
        <Feedback {...resource} />
      </>
    );
  return <RoomEditor initial={resource.data[0]} reload={resource.refresh} />;
}
function RoomEditor({
  initial,
  reload,
}: {
  initial?: Layout;
  reload: () => Promise<unknown>;
}) {
  const [base, setBase] = useState(initial?.id),
    [bikes, setBikes] = useState<Bike[]>(initial?.bikes || []),
    [selected, setSelected] = useState(""),
    [preview, setPreview] = useState(false),
    [dirty, setDirty] = useState(false);
  const action = useAction();
  const renumber = (values: Bike[]) =>
    values
      .sort((a, b) => a.row - b.row || a.column - b.column)
      .map((b, i) => ({ ...b, number: i + 1 }));
  function add(row: number) {
    const column =
      Math.max(-1, ...bikes.filter((b) => b.row === row).map((b) => b.column)) +
      1;
    setBikes(
      renumber([
        ...bikes,
        {
          bikeId: `new-${crypto.randomUUID?.() || Math.random().toString(36).slice(2)}`,
          row,
          column,
          number: 0,
          state: "available",
        },
      ]),
    );
    setDirty(true);
  }
  function remove() {
    const retained = bikes.filter((b) => b.bikeId !== selected);
    const rows = [...new Set(retained.map((b) => b.row))].sort((a, b) => a - b);
    setBikes(
      renumber(
        retained.map((b) => ({
          ...b,
          row: rows.indexOf(b.row),
          column: retained.filter((x) => x.row === b.row && x.column < b.column)
            .length,
        })),
      ),
    );
    setSelected("");
    setDirty(true);
  }
  async function save() {
    await action.run(async () => {
      const saved = await request<Layout>("/spinning/layouts", "POST", {
        baseLayoutId: base,
        bikes: bikes.map((b) => ({
          bikeId: b.bikeId.startsWith("new-") ? null : b.bikeId,
          row: b.row,
          column: b.column,
        })),
      });
      setBase(saved.id);
      setBikes(saved.bikes);
      setDirty(false);
      await reload();
    });
  }
  return (
    <>
      <div className="toolbar">
        <div>
          <p className="eyebrow">Configuration de la salle</p>
          <h1>Salle de Spinning</h1>
        </div>
        <span className="capacity">{bikes.length} vélos</span>
      </div>
      <p>
        Ajoutez les vélos dans leur disposition réelle. Chaque enregistrement
        crée un nouveau plan pour les prochaines séances. Les séances déjà
        programmées gardent leur plan.
      </p>
      <section className="panel">
        <BikePlan
          bikes={bikes}
          selected={selected}
          editing
          onSelect={(b) => setSelected(b.bikeId)}
          onAdd={add}
          onAddRow={() => add(Math.max(-1, ...bikes.map((b) => b.row)) + 1)}
        />
        <div className="form-actions">
          <button
            className="action-button danger"
            disabled={!selected || action.busy}
            onClick={remove}
          >
            Supprimer le vélo sélectionné
          </button>
          <button
            className="action-button secondary"
            onClick={() => setPreview(true)}
          >
            Prévisualiser
          </button>
          <button
            className="action-button"
            disabled={!dirty || !bikes.length || action.busy}
            onClick={() => void save()}
          >
            Enregistrer le plan
          </button>
        </div>
        <ActionFeedback action={action} />
        <p className="notice">
          La suppression d’un vélo ayant des réservations futures sera refusée.
          Les identifiants des autres vélos sont conservés.
        </p>
      </section>
      {preview && (
        <Modal
          title="Prévisualisation du plan"
          onClose={() => setPreview(false)}
        >
          <BikePlan bikes={bikes} />
        </Modal>
      )}
    </>
  );
}
