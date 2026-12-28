const WMSOpacityControl = ({ opacity, onChange }) => (
  <label className="metsis-wms-opacity">
    <span>
      {Drupal.t("WMS opacity")}: {Math.round(opacity * 100)}%
    </span>
    <input
      type="range"
      min="0"
      max="1"
      step="0.01"
      value={opacity}
      onInput={(event) => onChange(Number(event.currentTarget.value))}
    />
  </label>
);

export default WMSOpacityControl;
