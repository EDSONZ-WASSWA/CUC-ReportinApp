/**
 * D25's cascade (L246.2): role, then zone or station, that zone's districts, that district's churches, or the
 * department, as `GET /admin/users/form-options` says each role needs. Searchable lists, a sheet on phones.
 */
import { useTranslation } from 'react-i18next';

import { useTerms } from '../../i18n/useTerms';
import { Combobox } from '../../ui/Combobox';
import { NeuCheckbox } from '../../ui/NeuCheckbox';
import { NeuSelect } from '../../ui/NeuSelect';
import { useDepartments, useOrgDirectory } from '../admin/api';
import { useChurches } from '../churches/api';
import { asks, pickDistrict, pickRole, pickZone, zoneLabel, zoneOptions, type Choice, type RoleOption } from './model';

type Props = {
  /** The roles offered; those the caller may not create are left out. */
  options: readonly RoleOption[];
  value: Choice;
  onChange: (value: Choice) => void;
  /** The server's refusal of one field. */
  errorAt?: { field: string; message: string } | null;
};

const id = (v: string | null) => (v ? Number(v) : null);
const str = (v: number | null) => (v === null ? null : String(v));

/** The pickers over the signed-in reads. */
export function CascadePicker(props: Props) {
  const zones = useOrgDirectory().data ?? [];
  const departments = useDepartments().data ?? [];
  const option = props.options.find((o) => o.role === props.value.role && o.can_create);
  const churches = useChurches(props.value.district_id ?? undefined, { activeOnly: true, enabled: props.value.district_id !== null && asks(option, 'church') }).data ?? [];
  return <CascadeFields {...props} zones={zones} departments={departments} churches={churches} />;
}

type Data = {
  zones: { id: number; name: string; type?: string; districts: { id: number; name: string }[] }[];
  /** Those of the chosen district. */
  churches: { id: number; name: string }[];
  departments?: { id: number; key: string; name: string; kind?: string }[];
};

/** The same steps over data the caller holds: self-registration has only its public directory (L259.2). */
export function CascadeFields({ options, value, onChange, errorAt, zones, churches, departments = [] }: Props & Data) {
  const { t } = useTranslation();
  const terms = useTerms();
  const offered = options.filter((o) => o.can_create);
  const option = offered.find((o) => o.role === value.role);
  const zone = zones.find((z) => z.id === value.zone_id);
  const error = (field: string) => (errorAt?.field === field ? errorAt.message : undefined);
  const optionalLabel = (label: string, optional: boolean) => (optional ? t('accounts.optional', { label }) : label);

  return (
    <>
      <Combobox
        label={t('common.role')}
        value={value.role || null}
        options={offered.map((o) => ({ value: o.role, label: terms.role(o.role) }))}
        onChange={(v) => onChange(pickRole(offered, v ?? ''))}
        error={error('role')}
      />
      {option && option.positions.length > 1 ? (
        <NeuSelect
          label={t('accounts.position_label')}
          value={value.position}
          options={option.positions.map((p) => ({ value: p, label: t(`accounts.position.${p}`, p) }))}
          onChange={(position) => onChange({ ...value, position })}
        />
      ) : null}
      {asks(option, 'zone') ? (
        <Combobox
          label={zoneLabel(zones, terms.level('zone'), terms.level('station'))}
          value={str(value.zone_id)}
          options={zoneOptions(zones, terms.level('station'))}
          onChange={(v) => onChange(pickZone(value, id(v)))}
          error={error('zone_id')}
        />
      ) : null}
      {asks(option, 'district') ? (
        <Combobox
          label={optionalLabel(terms.level('district'), !!option?.optional.includes('district'))}
          clearable={option?.optional.includes('district')}
          disabled={!zone}
          value={str(value.district_id)}
          options={(zone?.districts ?? []).map((d) => ({ value: String(d.id), label: d.name }))}
          onChange={(v) => onChange(pickDistrict(value, id(v)))}
          error={error('district_id')}
        />
      ) : null}
      {asks(option, 'church') ? (
        <Combobox
          label={optionalLabel(terms.level('church'), !!option?.optional.includes('church'))}
          clearable={option?.optional.includes('church')}
          disabled={value.district_id === null}
          value={str(value.church_id)}
          options={churches.map((c) => ({ value: String(c.id), label: c.name }))}
          onChange={(v) => onChange({ ...value, church_id: id(v) })}
          error={error('church_id')}
        />
      ) : null}
      {asks(option, 'department') ? (
        <Combobox
          label={t('common.department')}
          value={str(value.department_id)}
          options={departments.filter((d) => d.kind !== 'office').map((d) => ({ value: String(d.id), label: terms.department(d.key, d.name) }))}
          onChange={(v) => onChange({ ...value, department_id: id(v) })}
          error={error('department_id')}
        />
      ) : null}
      {option?.optional.includes('zone_leader') && value.district_id !== null ? (
        <NeuCheckbox
          label={t(zone?.type === 'station' ? 'admin.also_station_director' : 'admin.also_zone_leader', { zone: zone?.name ?? '' })}
          value={value.zone_leader}
          onChange={(zone_leader) => onChange({ ...value, zone_leader })}
        />
      ) : null}
    </>
  );
}
